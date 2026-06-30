<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\AIGateway;
use App\Services\FocusedCustomersService;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * FocusedCustomersController
 * --------------------------
 * Mobile-facing endpoint for "Today's Focus" screen. Returns the AI-ranked
 * top 6-8 dealers a rep should visit today in their resolved city.
 *
 * City resolution (per user spec, Apr 29):
 *   "Focused customer should come from the punch-in city after the
 *    attendance is punched in for the day."
 *   Order:
 *   1. ?city_id=X (manual override — admin / debug only)
 *   2. Today's punch-in → linked tour_details.visited_cityid
 *   3. Today's punch-in but no city captured → 400 with hint
 *   4. No punch-in at all → 400 "punch in first"
 *
 * Once-per-day rule (per user spec):
 *   "Focused customers can come only once a day so no refresh is needed."
 *   - Cache TTL = seconds until midnight.
 *   - The Refresh path / lock have been removed entirely.
 *   - Generation is on-demand (rep taps "Generate"), but only ONE generation
 *     per rep+date+city is allowed; subsequent calls return the cached list.
 */
class FocusedCustomersController extends Controller
{
    /** Cache version — bump to invalidate all cached focus lists. */
    private const CACHE_VERSION = 'v3';

    /** Concurrency guard — same pattern as PreVisitBriefController. */
    private const GENERATION_LOCK_TTL_S  = 60;
    private const GENERATION_LOCK_WAIT_S = 8;

    public function __construct(
        private FocusedCustomersService $focusService,
        private AIGateway $aiGateway,
    ) {}

    /**
     * GET /api/focused-customers/today
     *
     * Query params:
     *   - city_id (optional) — explicit override, wins over auto-resolution
     *
     * NOTE: refresh is no longer a query param. The list is once-per-day.
     */
    public function today(Request $request): JsonResponse
    {
        $userId = $request->user()?->id;
        $date   = now()->toDateString();

        // 1. Resolve city.
        $resolution = $this->resolveCity($request, $userId, $date);
        if (! $resolution['city_id']) {
            return response()->json([
                'status'  => false,
                'message' => $resolution['message'],
                'reason'  => $resolution['reason'],
            ], 400);
        }
        $cityId = $resolution['city_id'];

        $cacheKey = sprintf('focus:%s:%d:%d:%s', self::CACHE_VERSION, $userId ?? 0, $cityId, $date);

        // 2. Cache hit → return immediately. This is the once-per-day path:
        //    if a focus list was already generated today, every subsequent
        //    request gets the same list.
        if ($cached = Cache::get($cacheKey)) {
            $cached['cached']      = true;
            $cached['cache_age_s'] = isset($cached['generated_at'])
                ? max(0, time() - strtotime($cached['generated_at']))
                : null;
            return response()->json($cached);
        }

        // 3. Cache miss — generate under a lock (concurrency guard so a
        //    double-tap on Generate doesn't fire two AI calls).
        $lockKey = sprintf('focus_lock:%s:%d:%d:%s', self::CACHE_VERSION, $userId ?? 0, $cityId, $date);
        $lock    = Cache::lock($lockKey, self::GENERATION_LOCK_TTL_S);

        try {
            $payload = $lock->block(self::GENERATION_LOCK_WAIT_S, function () use ($cacheKey, $userId, $cityId, $date, $resolution) {
                // Re-check cache: a sibling request may have populated it.
                if ($alreadyCached = Cache::get($cacheKey)) {
                    $alreadyCached['cached']      = true;
                    $alreadyCached['cache_age_s'] = isset($alreadyCached['generated_at'])
                        ? max(0, time() - strtotime($alreadyCached['generated_at']))
                        : null;
                    return $alreadyCached;
                }

                // Step 4a: gather candidates (no AI cost).
                $svcResult = $this->focusService->getCandidates(
                    userId: $userId ?? 0,
                    cityId: $cityId,
                    date:   $date,
                );

                // Step 4b: empty pool → DON'T call AI. Return empty + DON'T
                // cache it (so a later order/visit naturally enables candidates).
                if (empty($svcResult['candidates'])) {
                    return [
                        'status'             => true,
                        'city_id'            => $cityId,
                        'city_name'          => $svcResult['city_name'],
                        'city_source'        => $resolution['source'],
                        'tour_planned_today' => $svcResult['tour_planned_today'],
                        'tour_objectives'    => $svcResult['tour_objectives'],
                        'ranked'             => [],
                        'message'            => 'No focused customers in this city today.',
                        'generated_at'       => now()->toIso8601String(),
                        'cached'             => false,
                    ];
                }

                // Step 4c: AI ranks the candidates.
                $aiResponse = $this->aiGateway->focusedCustomers($svcResult);
                $ranked     = $aiResponse['ranked'] ?? [];

                // Step 4d: stitch dealer names + addresses back onto the AI ranking.
                $byId = collect($svcResult['candidates'])->keyBy('customer_id');
                $hydrated = [];
                foreach ($ranked as $r) {
                    $cand = $byId[$r['customer_id']] ?? null;
                    if (! $cand) continue;
                    $hydrated[] = [
                        'customer_id'    => $r['customer_id'],
                        'priority'       => $r['priority'] ?? null,
                        'objective'      => $r['objective'] ?? '',
                        'primary_signal' => $r['primary_signal'] ?? null,
                        'name'           => $cand['name'] ?? null,
                        'mobile'         => $cand['mobile'] ?? null,
                        'address'        => $cand['address'] ?? null,
                        'signals'        => $cand['signals'] ?? [],
                        'lifetime_value_fmt'    => $cand['facts']['lifetime_value_fmt'] ?? null,
                        'last_visit_days_ago'   => $cand['facts']['last_visit_days_ago'] ?? null,
                        'outstanding_total_fmt' => $cand['facts']['outstanding_total_fmt'] ?? null,
                    ];
                }
                usort($hydrated, fn ($a, $b) => ($a['priority'] ?? 99) <=> ($b['priority'] ?? 99));

                $fresh = [
                    'status'             => true,
                    'city_id'            => $cityId,
                    'city_name'          => $svcResult['city_name'],
                    'city_source'        => $resolution['source'],
                    'tour_planned_today' => $svcResult['tour_planned_today'],
                    'tour_objectives'    => $svcResult['tour_objectives'],
                    'ranked'             => $hydrated,
                    'model_used'         => $aiResponse['model_used'] ?? null,
                    'generated_at'       => now()->toIso8601String(),
                    'cached'             => false,
                    'elapsed_ms'         => $aiResponse['elapsed_ms'] ?? null,
                ];

                // Cache TTL until midnight — the once-per-day enforcement.
                $secondsUntilMidnight = max(60, now()->endOfDay()->diffInSeconds(now()));
                Cache::put($cacheKey, $fresh, $secondsUntilMidnight);
                return $fresh;
            });
        } catch (LockTimeoutException $e) {
            Log::info('FocusedCustomersController: generation lock timeout', [
                'user_id' => $userId, 'city_id' => $cityId,
            ]);
            return response()->json([
                'status'  => false,
                'message' => 'Focus list is being prepared. Try again in a moment.',
            ], 202);
        } catch (Throwable $e) {
            Log::error('FocusedCustomersController: failed to generate focus list', [
                'user_id'  => $userId,
                'city_id'  => $cityId,
                'error'    => $e->getMessage(),
            ]);
            return response()->json([
                'status'  => false,
                'message' => 'Could not generate focus list right now.',
            ], 503);
        }

        return response()->json($payload);
    }

    // -----------------------------------------------------------------------
    // City resolution (NEW: punch-in driven)
    // -----------------------------------------------------------------------

    /**
     * Resolve which city to load focused customers for.
     *
     * Priority:
     *   1. Explicit ?city_id=X (admin override / debug)
     *   2. Today's punch-in attendance → tour_details.visited_cityid
     *   3. Otherwise 400 with a reason the UI can branch on:
     *      - 'no_punchin'      → rep hasn't punched in today
     *      - 'no_city_captured'→ punched in but no tour/city was selected
     *      - 'invalid_city_id' → bad ?city_id override
     *
     * Returns ['city_id' => int|null, 'source' => string|null,
     *          'message' => str|null, 'reason' => str|null].
     */
    private function resolveCity(Request $request, ?int $userId, string $date): array
    {
        // 1. Explicit override (admin / debug)
        if ($request->filled('city_id')) {
            $cid = (int) $request->input('city_id');
            $exists = DB::table('cities')->where('id', $cid)->exists();
            if ($exists) {
                return ['city_id' => $cid, 'source' => 'manual', 'message' => null, 'reason' => null];
            }
            return [
                'city_id' => null,
                'source'  => null,
                'message' => 'Invalid city_id.',
                'reason'  => 'invalid_city_id',
            ];
        }

        if (! $userId) {
            return [
                'city_id' => null,
                'source'  => null,
                'message' => 'Login required.',
                'reason'  => 'no_user',
            ];
        }

        // 2. Today's punch-in attendance
        $attendance = DB::table('attendances')
            ->where('user_id', $userId)
            ->whereDate('punchin_date', $date)
            ->whereNull('deleted_at')
            ->orderByDesc('id')
            ->select('id', 'tourid', 'city_id', 'punchin_address')
            ->first();

        if (! $attendance) {
            return [
                'city_id' => null,
                'source'  => null,
                'message' => 'Punch in first to see today\'s focus list.',
                'reason'  => 'no_punchin',
            ];
        }

        // 2a. Punch-in linked to one or more tour_programmes via tourid (CSV).
        //     The actual selected city for the day lives in tour_details.visited_cityid.
        if (! empty($attendance->tourid)) {
            $tourIds = array_filter(array_map('intval', explode(',', $attendance->tourid)));
            if (! empty($tourIds)) {
                $cid = DB::table('tour_details')
                    ->whereIn('tourid', $tourIds)
                    ->whereNotNull('visited_cityid')
                    ->orderByDesc('id')
                    ->value('visited_cityid');
                if ($cid) {
                    return [
                        'city_id' => (int) $cid,
                        'source'  => 'punchin_tour',
                        'message' => null,
                        'reason'  => null,
                    ];
                }

                // No visited_cityid yet on the linked tour_detail — fall back
                // to tour_programmes.town if the rep already created a tour
                // entry but punch-in didn't write tour_details for some reason.
                $town = DB::table('tour_programmes')
                    ->whereIn('id', $tourIds)
                    ->whereNull('deleted_at')
                    ->orderByDesc('id')
                    ->value('town');
                if ($town) {
                    // `town` may be a numeric city_id OR a city_name string.
                    if (ctype_digit((string) $town)) {
                        $exists = DB::table('cities')->where('id', (int) $town)->exists();
                        if ($exists) {
                            return ['city_id' => (int) $town, 'source' => 'punchin_tour_town', 'message' => null, 'reason' => null];
                        }
                    }
                    $cid = DB::table('cities')
                        ->whereRaw('LOWER(city_name) = ?', [strtolower(trim($town))])
                        ->value('id');
                    if ($cid) {
                        return [
                            'city_id' => (int) $cid,
                            'source'  => 'punchin_tour_town',
                            'message' => null,
                            'reason'  => null,
                        ];
                    }
                }
            }
        }

        // 2b. NEW fallback: ad-hoc punch-in without a tour, but the rep
        //     selected a city in the punch-in dropdown — that lands in
        //     attendances.city_id directly.
        if (! empty($attendance->city_id)) {
            $exists = DB::table('cities')->where('id', $attendance->city_id)->exists();
            if ($exists) {
                return [
                    'city_id' => (int) $attendance->city_id,
                    'source'  => 'punchin_direct',
                    'message' => null,
                    'reason'  => null,
                ];
            }
        }

        // 2c. Punched in but couldn't pin a city. Tell the UI politely.
        return [
            'city_id' => null,
            'source'  => null,
            'message' => 'No city captured at punch-in. Add a city to your tour plan or use ?city_id to override.',
            'reason'  => 'no_city_captured',
        ];
    }
}
