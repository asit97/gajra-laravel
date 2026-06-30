<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * PreVisitBriefService
 * --------------------
 * Pure data-prep layer for the mobile "Pre-Visit Brief" feature.
 *
 * Given a dealer (customers.id) and the requesting sales rep (users.id),
 * this service gathers the facts that the AI needs to write a brief:
 *   - last visit (date, summary, AI signals if available)
 *   - last order (date, value)
 *   - outstanding payments (amount + oldest overdue)
 *   - recent SKU drops (products historically bought but not in last 60d)
 *   - lifetime summary (totals to give the AI scale)
 *
 * IMPORTANT: This file is AI-FREE. It just returns a structured array.
 * The AI call lives in the Python ai-service and is invoked separately
 * (Chunk B). Keeping the data prep in PHP means the rep, dealer, and
 * tenant scoping all happen inside Laravel where auth lives.
 */
class PreVisitBriefService
{
    /**
     * Master entry point. Returns the full facts array for one dealer.
     *
     * The $userId is the sales rep currently viewing the dealer — we pass
     * it through in case we later want rep-specific facts (e.g. "you
     * personally last visited 22 days ago" vs team-wide last visit).
     * For v1 we use team-wide facts; the param is reserved.
     */
    public function getFacts(int $dealerId, ?int $userId = null): array
    {
        return [
            'dealer'             => $this->dealerHeader($dealerId),
            'last_visit'         => $this->lastVisit($dealerId),
            'last_order'         => $this->lastOrder($dealerId),
            'outstanding'        => $this->outstanding($dealerId),
            'recent_sku_drops'   => $this->recentSkuDrops($dealerId),
            'lifetime_summary'   => $this->lifetimeSummary($dealerId),
            'generated_at'       => now()->toIso8601String(),
        ];
    }

    /**
     * Basic dealer info — gives the AI context like name and zone so it
     * can phrase the brief naturally ("ABC Distributors in Indore...").
     */
    private function dealerHeader(int $dealerId): ?array
    {
        $row = DB::table('customers')
            ->where('id', $dealerId)
            ->select('id', 'name', 'first_name', 'last_name', 'mobile', 'email', 'latitude', 'longitude')
            ->first();

        if (! $row) {
            return null;
        }

        return [
            'id'     => $row->id,
            'name'   => $row->name ?: trim(($row->first_name ?? '') . ' ' . ($row->last_name ?? '')),
            'mobile' => $row->mobile,
        ];
    }

    /**
     * Last visit to this dealer (any rep). Joins visit_report_enrichments
     * to pull AI-extracted signals if Pilot #1 already enriched it.
     */
    private function lastVisit(int $dealerId): ?array
    {
        $row = DB::table('visit_reports as vr')
            ->leftJoin('visit_report_enrichments as e', 'e.visit_report_id', '=', 'vr.id')
            ->leftJoin('users as u', 'u.id', '=', 'vr.user_id')
            ->where('vr.customer_id', $dealerId)
            ->whereNull('vr.deleted_at')
            ->orderByDesc('vr.created_at')
            ->select(
                'vr.id',
                'vr.report_title',
                'vr.description',
                'vr.next_visit',
                'vr.created_at',
                'u.name as rep_name',
                'e.signals',
                'e.competitors',
                'e.products as ai_products',
                'e.sentiment',
                'e.next_action_date'
            )
            ->first();

        if (! $row) {
            return null;
        }

        $visitDate = Carbon::parse($row->created_at);

        return [
            'date'             => $visitDate->toDateString(),
            'days_ago'         => $visitDate->diffInDays(now()),
            'rep_name'         => $row->rep_name,
            'title'            => $row->report_title,
            // Description can be long & noisy; cap to 500 chars for the prompt
            'description'      => $row->description ? mb_substr($row->description, 0, 500) : null,
            'next_visit'       => $row->next_visit,
            // These are JSON columns from Pilot #1 — decode if present
            'signals'          => $this->decodeJson($row->signals),
            'competitors'      => $this->decodeJson($row->competitors),
            'products'         => $this->decodeJson($row->ai_products),
            'sentiment'        => $row->sentiment,
            'next_action_date' => $row->next_action_date,
        ];
    }

    /**
     * Last placed order for this dealer.
     * In FieldKonnect schema, the dealer is the BUYER → orders.buyer_id.
     */
    private function lastOrder(int $dealerId): ?array
    {
        $row = DB::table('orders')
            ->where('buyer_id', $dealerId)
            ->whereNull('deleted_at')
            ->orderByDesc('order_date')
            ->select('id', 'orderno', 'order_date', 'total_qty')
            ->first();

        if (! $row) {
            return null;
        }

        // Sum line totals — orders table stores totals split across columns,
        // but the most reliable single number is SUM(order_details.line_total).
        $value = (float) DB::table('order_details')
            ->where('order_id', $row->id)
            ->sum('line_total');

        $orderDate = Carbon::parse($row->order_date);

        return [
            'order_no'   => $row->orderno,
            'date'       => $orderDate->toDateString(),
            'days_ago'   => $orderDate->diffInDays(now()),
            'total_qty'  => (int) $row->total_qty,
            'value'      => round($value, 2),
            'value_fmt'  => self::formatRupees($value),
        ];
    }

    /**
     * Outstanding = sum of unpaid invoice balance for this dealer,
     * plus the oldest overdue invoice's days_overdue.
     *
     * Outstanding per invoice = grand_total - paid_amount.
     * "Overdue" = due_date < today AND balance > 0.
     */
    private function outstanding(int $dealerId): array
    {
        $rows = DB::table('invoices')
            ->where('customer_id', $dealerId)
            ->whereRaw('COALESCE(paid_amount,0) < grand_total')
            ->select(
                'invoice_no',
                'invoice_date',
                'due_date',
                'grand_total',
                DB::raw('COALESCE(paid_amount,0) as paid_amount'),
                DB::raw('(grand_total - COALESCE(paid_amount,0)) as balance')
            )
            ->get();

        $totalOutstanding = (float) $rows->sum('balance');

        // Oldest overdue invoice (if any)
        $today = now()->toDateString();
        $oldestOverdue = $rows
            ->filter(fn ($r) => $r->due_date && $r->due_date < $today && $r->balance > 0)
            ->sortBy('due_date')
            ->first();

        $daysOverdue = $oldestOverdue
            ? Carbon::parse($oldestOverdue->due_date)->diffInDays(now())
            : 0;

        return [
            'total'          => round($totalOutstanding, 2),
            'total_fmt'      => self::formatRupees($totalOutstanding),
            'invoice_count'  => $rows->count(),
            'days_overdue'   => $daysOverdue,
            'oldest_invoice' => $oldestOverdue?->invoice_no,
        ];
    }

    /**
     * Products this dealer used to buy regularly but has dropped recently.
     * Heuristic: bought ≥1 time in the 180d-before-60d window, but ZERO
     * times in the last 60 days. Returns top 5 by historical frequency.
     */
    private function recentSkuDrops(int $dealerId): array
    {
        $now      = now();
        $cutoff60 = $now->copy()->subDays(60)->toDateString();
        $cutoff240 = $now->copy()->subDays(240)->toDateString();

        // Products historically bought (60-240 days ago window)
        $historicalIds = DB::table('orders as o')
            ->join('order_details as od', 'od.order_id', '=', 'o.id')
            ->where('o.buyer_id', $dealerId)
            ->whereBetween('o.order_date', [$cutoff240, $cutoff60])
            ->groupBy('od.product_id')
            ->pluck(DB::raw('COUNT(*) as freq'), 'od.product_id');

        if ($historicalIds->isEmpty()) {
            return [];
        }

        // Products bought recently (last 60d)
        $recentIds = DB::table('orders as o')
            ->join('order_details as od', 'od.order_id', '=', 'o.id')
            ->where('o.buyer_id', $dealerId)
            ->where('o.order_date', '>=', $cutoff60)
            ->pluck('od.product_id')
            ->unique();

        // Dropped = historical minus recent
        $droppedIds = array_diff($historicalIds->keys()->toArray(), $recentIds->toArray());

        if (empty($droppedIds)) {
            return [];
        }

        // Resolve to product names + sort by historical frequency
        $names = DB::table('products')
            ->whereIn('id', $droppedIds)
            ->pluck('product_name', 'id');

        $result = [];
        foreach ($droppedIds as $pid) {
            if (isset($names[$pid])) {
                $result[] = [
                    'product_id' => $pid,
                    'name'       => $names[$pid],
                    'past_freq'  => (int) $historicalIds[$pid],
                ];
            }
        }

        // Top 5 by frequency
        usort($result, fn ($a, $b) => $b['past_freq'] <=> $a['past_freq']);
        return array_slice($result, 0, 5);
    }

    /**
     * Lifetime totals — gives the AI a sense of scale so it doesn't say
     * "low engagement" for a dealer that's actually a top buyer.
     */
    private function lifetimeSummary(int $dealerId): array
    {
        $orderStats = DB::table('orders as o')
            ->leftJoin('order_details as od', 'od.order_id', '=', 'o.id')
            ->where('o.buyer_id', $dealerId)
            ->whereNull('o.deleted_at')
            ->selectRaw('COUNT(DISTINCT o.id) as order_count, COALESCE(SUM(od.line_total),0) as total_value')
            ->first();

        $visitCount = DB::table('visit_reports')
            ->where('customer_id', $dealerId)
            ->whereNull('deleted_at')
            ->count();

        $totalValue = (float) ($orderStats->total_value ?? 0);

        return [
            'order_count'      => (int) ($orderStats->order_count ?? 0),
            'total_value'      => round($totalValue, 2),
            'total_value_fmt'  => self::formatRupees($totalValue),
            'visit_count'      => $visitCount,
        ];
    }

    /**
     * Safe JSON decoder — pilot #1 stored signals/competitors/products as
     * JSON strings. Returns null if empty or malformed (we don't want a
     * bad enrichment to break the brief).
     */
    private function decodeJson(?string $raw): mixed
    {
        if (! $raw) {
            return null;
        }
        $decoded = json_decode($raw, true);
        return json_last_error() === JSON_ERROR_NONE ? $decoded : null;
    }

    /**
     * Format a rupee amount in Indian short form: ₹17,777 / ₹1.4L / ₹1.31 Cr.
     *
     * WHY: LLMs hallucinate currency conversions (we caught Claude writing
     * "₹13.1L" for ₹1.31 Cr — off by 10×). Pre-formatting in PHP and feeding
     * the string to Claude as `*_fmt` removes that risk entirely.
     *
     * Thresholds:
     *   < 1,00,000        → ₹17,777     (use thousands commas)
     *   < 1,00,00,000     → ₹1.4L       (lakhs, 1 decimal, trim trailing zeros)
     *   ≥ 1,00,00,000     → ₹1.31 Cr    (crores, 2 decimals, trim trailing zeros)
     */
    public static function formatRupees(?float $amount): string
    {
        if ($amount === null || $amount == 0.0) {
            return '₹0';
        }
        if ($amount < 100000) {
            return '₹' . number_format($amount, 0);
        }
        if ($amount < 10000000) {
            $lakhs = $amount / 100000;
            $str = rtrim(rtrim(number_format($lakhs, 1), '0'), '.');
            return '₹' . $str . 'L';
        }
        $crores = $amount / 10000000;
        $str = rtrim(rtrim(number_format($crores, 2), '0'), '.');
        return '₹' . $str . ' Cr';
    }
}
