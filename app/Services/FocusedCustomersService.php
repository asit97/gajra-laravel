<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * FocusedCustomersService
 * -----------------------
 * Pure data-prep layer for the "Today's Focus" mobile feature.
 *
 * Given a sales rep + a city, this service returns up to ~25 candidate
 * dealers in that city tagged with WHY they're worth visiting today. The
 * AI ranking layer (Python /focused-customers, chunk F2) then trims this
 * to the top 6-8 with priority order + an objective sentence per dealer.
 *
 * IMPORTANT: This file is AI-FREE. It just runs SQL.
 *
 * Signals (4 are dealer-level and gate inclusion; 1 is a city-level flag):
 *
 *   1. dropped_sku       — bought a SKU ≥1× in the 60-240d window, 0× in
 *                          the last 60d. Re-engage opportunity.
 *   2. overdue           — has an invoice past due_date with balance > 0.
 *                          Collection target.
 *   3. gone_quiet_big    — no visit in 30d AND lifetime value above the
 *                          city median. Revive risk.
 *   4. high_ltv          — top 20% of dealers in this city by lifetime
 *                          order value. Protect & grow.
 *   5. tour_planned_today — (city-level flag) the rep has a tour_programmes
 *                          entry for THIS city today. Doesn't gate
 *                          inclusion; passed as context for AI.
 *
 * Selection rule: dealer must match ≥1 of signals 1–4 to enter the pool.
 * Pool is sorted by signal count desc, then lifetime value desc, then capped at 25.
 */
class FocusedCustomersService
{
    /** Hard cap on candidates returned. Keeps the AI prompt cheap. */
    private const CANDIDATE_CAP = 25;

    /** "Gone quiet" threshold: days since last visit. */
    private const QUIET_DAYS = 30;

    /** "Dropped SKU" lookback windows. */
    private const RECENT_WINDOW_DAYS    = 60;
    private const HISTORICAL_WINDOW_DAYS = 240;

    /**
     * Master entry point.
     *
     * @param int    $userId  The sales rep currently viewing the screen.
     * @param int    $cityId  cities.id — resolved by the controller.
     * @param string|null $date  YYYY-MM-DD; defaults to today.
     */
    public function getCandidates(int $userId, int $cityId, ?string $date = null): array
    {
        $date = $date ?: now()->toDateString();

        // 1. Base pool: all live dealers in this city (via addresses join).
        $dealersInCity = DB::table('customers as c')
            ->join('addresses as a', 'a.customer_id', '=', 'c.id')
            ->leftJoin('cities as ct', 'ct.id', '=', 'a.city_id')
            ->where('a.city_id', $cityId)
            ->whereNull('c.deleted_at')
            ->where('c.active', 'Y')
            ->select(
                'c.id',
                'c.name',
                'c.first_name',
                'c.last_name',
                'c.mobile',
                'a.address1',
                'a.locality',
                'ct.city_name',
            )
            ->get();

        if ($dealersInCity->isEmpty()) {
            return [
                'city_id'             => $cityId,
                'city_name'           => null,
                'tour_planned_today'  => false,
                'tour_objectives'     => null,
                'candidates'          => [],
            ];
        }

        $dealerIds = $dealersInCity->pluck('id');

        // 2. Compute each signal as a set of dealer_ids that match.
        //    Each helper does ONE bulk query — no N+1 even at 1000+ dealers.
        $droppedSet     = $this->dealersWithDroppedSkus($dealerIds);
        $overdueSet     = $this->dealersWithOverdue($dealerIds);
        $goneQuietSet   = $this->dealersGoneQuietBig($dealerIds);
        $highLtvSet     = $this->dealersHighLtv($dealerIds);

        // 3. Mini-facts per dealer — one combined query, keyed by dealer_id.
        $miniFacts = $this->miniFactsBulk($dealerIds);

        // 4. City-level tour plan flag for context.
        $tourFlag = $this->tourPlanForToday($userId, $cityId, $date);

        // 5. Build candidate rows. Skip dealers with zero signals.
        $candidates = [];
        foreach ($dealersInCity as $d) {
            $signals = [];
            if ($droppedSet->contains($d->id))   $signals[] = 'dropped_sku';
            if ($overdueSet->contains($d->id))   $signals[] = 'overdue';
            if ($goneQuietSet->contains($d->id)) $signals[] = 'gone_quiet_big';
            if ($highLtvSet->contains($d->id))   $signals[] = 'high_ltv';

            if (empty($signals)) {
                continue;
            }

            $facts = $miniFacts[$d->id] ?? [];

            $candidates[] = [
                'customer_id' => $d->id,
                'name'        => $d->name ?: trim(($d->first_name ?? '') . ' ' . ($d->last_name ?? '')),
                'mobile'      => $d->mobile,
                'address'     => trim(($d->address1 ?? '') . (($d->locality ?? '') ? ', ' . $d->locality : '')),
                'signals'     => $signals,
                'facts'       => $facts,
                // Internal sort key: signals * 10 + (lifetime value tier 0-9).
                // Lets a 2-signal dealer outrank a 1-signal dealer regardless of LTV.
                '_score'      => count($signals) * 10 + min(9, (int) (($facts['lifetime_value'] ?? 0) / 1000000)),
            ];
        }

        // 6. Sort: most signals first, then lifetime value as tiebreaker.
        usort($candidates, fn ($a, $b) => $b['_score'] <=> $a['_score']);

        // 7. Cap so the AI prompt stays small (~25 dealers × ~150 tokens = ~4k input tokens).
        $candidates = array_slice($candidates, 0, self::CANDIDATE_CAP);

        // 8. Drop the internal _score before returning.
        $candidates = array_map(fn ($c) => array_diff_key($c, ['_score' => true]), $candidates);

        return [
            'city_id'            => $cityId,
            'city_name'          => $dealersInCity->first()->city_name,
            'tour_planned_today' => (bool) $tourFlag,
            'tour_objectives'    => $tourFlag['objectives'] ?? null,
            'candidates'         => $candidates,
        ];
    }

    // -----------------------------------------------------------------------
    // Signal queries — each returns Collection<dealer_id>
    // -----------------------------------------------------------------------

    /**
     * Dealers who bought a product in the 60-240d window but ZERO times in
     * the last 60d. Strong re-engagement signal.
     */
    private function dealersWithDroppedSkus(Collection $dealerIds): Collection
    {
        $now       = now();
        $cutoff60  = $now->copy()->subDays(self::RECENT_WINDOW_DAYS)->toDateString();
        $cutoff240 = $now->copy()->subDays(self::HISTORICAL_WINDOW_DAYS)->toDateString();

        // Sub-query: (dealer, product) pairs bought in the historical window.
        $historical = DB::table('orders as o')
            ->join('order_details as od', 'od.order_id', '=', 'o.id')
            ->whereIn('o.buyer_id', $dealerIds)
            ->whereBetween('o.order_date', [$cutoff240, $cutoff60])
            ->select('o.buyer_id', 'od.product_id')
            ->distinct();

        // Sub-query: (dealer, product) pairs bought in the recent window.
        $recent = DB::table('orders as o')
            ->join('order_details as od', 'od.order_id', '=', 'o.id')
            ->whereIn('o.buyer_id', $dealerIds)
            ->where('o.order_date', '>=', $cutoff60)
            ->select('o.buyer_id', 'od.product_id')
            ->distinct();

        // Dealers with at least one historical pair NOT present in recent set.
        // Cross-DB-safe: do a left-join in SQL.
        $rows = DB::query()
            ->fromSub($historical, 'h')
            ->leftJoinSub($recent, 'r', function ($join) {
                $join->on('h.buyer_id', '=', 'r.buyer_id')
                    ->on('h.product_id', '=', 'r.product_id');
            })
            ->whereNull('r.product_id')
            ->select('h.buyer_id')
            ->distinct()
            ->pluck('buyer_id');

        return collect($rows);
    }

    /**
     * Dealers with at least one invoice past due_date and unpaid balance > 0.
     */
    private function dealersWithOverdue(Collection $dealerIds): Collection
    {
        $today = now()->toDateString();
        return collect(
            DB::table('invoices')
                ->whereIn('customer_id', $dealerIds)
                ->whereNotNull('due_date')
                ->where('due_date', '<', $today)
                ->whereRaw('COALESCE(paid_amount,0) < grand_total')
                ->select('customer_id')
                ->distinct()
                ->pluck('customer_id')
        );
    }

    /**
     * Dealers with no visit in the last QUIET_DAYS days AND lifetime order
     * value at or above the median for this city's pool. "Big and ignored."
     */
    private function dealersGoneQuietBig(Collection $dealerIds): Collection
    {
        $cutoff = now()->copy()->subDays(self::QUIET_DAYS)->toDateString();

        // Most recent visit per dealer (or never visited).
        $lastVisits = DB::table('visit_reports')
            ->whereIn('customer_id', $dealerIds)
            ->whereNull('deleted_at')
            ->groupBy('customer_id')
            ->select('customer_id', DB::raw('MAX(created_at) as last_visit_at'))
            ->get()
            ->keyBy('customer_id');

        // Lifetime value per dealer.
        $values = DB::table('orders as o')
            ->join('order_details as od', 'od.order_id', '=', 'o.id')
            ->whereIn('o.buyer_id', $dealerIds)
            ->whereNull('o.deleted_at')
            ->groupBy('o.buyer_id')
            ->select('o.buyer_id', DB::raw('SUM(od.line_total) as lv'))
            ->pluck('lv', 'o.buyer_id');

        if ($values->isEmpty()) {
            return collect();
        }

        // Median lifetime value across this city's dealers (cheap on small pools).
        $sorted = $values->values()->sort()->values();
        $median = $sorted->get((int) floor($sorted->count() / 2)) ?? 0;

        $quiet = collect();
        foreach ($dealerIds as $id) {
            $lv = (float) ($values[$id] ?? 0);
            if ($lv < $median) {
                continue;
            }
            $lastAt = $lastVisits->get($id)?->last_visit_at;
            if ($lastAt === null || $lastAt < $cutoff) {
                $quiet->push($id);
            }
        }
        return $quiet;
    }

    /**
     * Top 20% of dealers in this city by lifetime order value.
     */
    private function dealersHighLtv(Collection $dealerIds): Collection
    {
        $values = DB::table('orders as o')
            ->join('order_details as od', 'od.order_id', '=', 'o.id')
            ->whereIn('o.buyer_id', $dealerIds)
            ->whereNull('o.deleted_at')
            ->groupBy('o.buyer_id')
            ->select('o.buyer_id', DB::raw('SUM(od.line_total) as lv'))
            ->orderByDesc('lv')
            ->get();

        if ($values->isEmpty()) {
            return collect();
        }

        $cutoffIndex = max(1, (int) ceil($values->count() * 0.2));
        return $values->take($cutoffIndex)->pluck('buyer_id');
    }

    // -----------------------------------------------------------------------
    // Mini-facts (per-dealer summary used by AI for ranking)
    // -----------------------------------------------------------------------

    /**
     * Returns array keyed by dealer_id with the minimal facts AI needs:
     *   - days since last visit
     *   - days since last order
     *   - outstanding total + formatted
     *   - lifetime value + formatted
     *   - lifetime order count
     *   - top 3 dropped SKU names with historical frequency
     *
     * One combined query per metric — no per-dealer roundtrips.
     */
    private function miniFactsBulk(Collection $dealerIds): array
    {
        $today = now();

        // Last visit per dealer
        $lastVisit = DB::table('visit_reports')
            ->whereIn('customer_id', $dealerIds)
            ->whereNull('deleted_at')
            ->groupBy('customer_id')
            ->select('customer_id', DB::raw('MAX(created_at) as last_at'))
            ->pluck('last_at', 'customer_id');

        // Last order per dealer
        $lastOrder = DB::table('orders')
            ->whereIn('buyer_id', $dealerIds)
            ->whereNull('deleted_at')
            ->groupBy('buyer_id')
            ->select('buyer_id', DB::raw('MAX(order_date) as last_at'))
            ->pluck('last_at', 'buyer_id');

        // Outstanding per dealer (sum of unpaid invoice balances)
        $outstanding = DB::table('invoices')
            ->whereIn('customer_id', $dealerIds)
            ->whereRaw('COALESCE(paid_amount,0) < grand_total')
            ->groupBy('customer_id')
            ->select('customer_id', DB::raw('SUM(grand_total - COALESCE(paid_amount,0)) as bal'))
            ->pluck('bal', 'customer_id');

        // Lifetime value + order count per dealer
        $lifetime = DB::table('orders as o')
            ->leftJoin('order_details as od', 'od.order_id', '=', 'o.id')
            ->whereIn('o.buyer_id', $dealerIds)
            ->whereNull('o.deleted_at')
            ->groupBy('o.buyer_id')
            ->select(
                'o.buyer_id',
                DB::raw('COUNT(DISTINCT o.id) as order_count'),
                DB::raw('COALESCE(SUM(od.line_total),0) as lv')
            )
            ->get()
            ->keyBy('buyer_id');

        // Top 3 dropped SKU names per dealer (with historical frequency).
        // Lets the AI write specific objectives like "Push GBS-680 (17× before)".
        $droppedSkus = $this->topDroppedSkusBulk($dealerIds);

        $out = [];
        foreach ($dealerIds as $id) {
            $lv      = (float) ($lifetime[$id]->lv ?? 0);
            $orders  = (int)   ($lifetime[$id]->order_count ?? 0);
            $os      = (float) ($outstanding[$id] ?? 0);
            $lvDate  = $lastVisit[$id] ?? null;
            $loDate  = $lastOrder[$id] ?? null;

            $out[$id] = [
                'last_visit_days_ago'   => $lvDate ? Carbon::parse($lvDate)->diffInDays($today) : null,
                'last_order_days_ago'   => $loDate ? Carbon::parse($loDate)->diffInDays($today) : null,
                'outstanding_total'     => round($os, 2),
                'outstanding_total_fmt' => PreVisitBriefService::formatRupees($os),
                'lifetime_value'        => round($lv, 2),
                'lifetime_value_fmt'    => PreVisitBriefService::formatRupees($lv),
                'lifetime_orders'       => $orders,
                'top_dropped_skus'      => $droppedSkus[$id] ?? [],
            ];
        }
        return $out;
    }

    /**
     * For each dealer in the pool, return the top 3 dropped SKUs by past
     * frequency. Bulk: one set of SQL queries serves the whole pool.
     *
     * Returns: [dealer_id => [['name' => str, 'freq' => int], ...]]
     */
    private function topDroppedSkusBulk(Collection $dealerIds): array
    {
        $now       = now();
        $cutoff60  = $now->copy()->subDays(self::RECENT_WINDOW_DAYS)->toDateString();
        $cutoff240 = $now->copy()->subDays(self::HISTORICAL_WINDOW_DAYS)->toDateString();

        // Historical (dealer, product, freq) — what they used to buy.
        $historical = DB::table('orders as o')
            ->join('order_details as od', 'od.order_id', '=', 'o.id')
            ->whereIn('o.buyer_id', $dealerIds)
            ->whereBetween('o.order_date', [$cutoff240, $cutoff60])
            ->groupBy('o.buyer_id', 'od.product_id')
            ->select('o.buyer_id', 'od.product_id', DB::raw('COUNT(*) as freq'));

        // Recent (dealer, product) — what they bought in the last 60d.
        $recent = DB::table('orders as o')
            ->join('order_details as od', 'od.order_id', '=', 'o.id')
            ->whereIn('o.buyer_id', $dealerIds)
            ->where('o.order_date', '>=', $cutoff60)
            ->select('o.buyer_id', 'od.product_id')
            ->distinct();

        // Dropped = historical pairs missing from recent set.
        $rows = DB::query()
            ->fromSub($historical, 'h')
            ->leftJoinSub($recent, 'r', function ($join) {
                $join->on('h.buyer_id', '=', 'r.buyer_id')
                    ->on('h.product_id', '=', 'r.product_id');
            })
            ->whereNull('r.product_id')
            ->orderByDesc('h.freq')
            ->select('h.buyer_id', 'h.product_id', 'h.freq')
            ->get();

        if ($rows->isEmpty()) {
            return [];
        }

        // Look up product names in bulk.
        $productIds = $rows->pluck('product_id')->unique();
        $names = DB::table('products')
            ->whereIn('id', $productIds)
            ->pluck('product_name', 'id');

        // Group by dealer, take top 3 (rows already sorted by freq desc).
        $out = [];
        foreach ($rows->groupBy('buyer_id') as $dealerId => $dealerRows) {
            $out[$dealerId] = $dealerRows->take(3)->map(fn ($r) => [
                'name' => $names[$r->product_id] ?? ('#' . $r->product_id),
                'freq' => (int) $r->freq,
            ])->values()->toArray();
        }
        return $out;
    }

    // -----------------------------------------------------------------------
    // Context: tour plan for today
    // -----------------------------------------------------------------------

    /**
     * Returns ['planned' => true, 'objectives' => '...'] if the rep has a
     * tour_programmes entry for today whose town matches this city, else
     * false. Match is case-insensitive on city name.
     */
    private function tourPlanForToday(int $userId, int $cityId, string $date): array|false
    {
        $cityName = DB::table('cities')->where('id', $cityId)->value('city_name');
        if (! $cityName) {
            return false;
        }

        $row = DB::table('tour_programmes')
            ->where('userid', $userId)
            ->where('date', $date)
            ->whereNull('deleted_at')
            ->whereRaw('LOWER(town) = ?', [strtolower($cityName)])
            ->select('objectives')
            ->first();

        if (! $row) {
            return false;
        }

        return [
            'planned'    => true,
            'objectives' => $row->objectives,
        ];
    }
}
