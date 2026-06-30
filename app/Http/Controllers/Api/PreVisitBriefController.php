<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\AIGateway;
use App\Services\PreVisitBriefService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * PreVisitBriefController
 * -----------------------
 * Mobile-facing endpoint that returns a pre-visit brief for a dealer.
 *
 * Flow:
 *   1. Validate dealer exists.
 *   2. Try cache (Redis, 6h TTL) — return immediately if hit.
 *   3. On miss: PreVisitBriefService → AIGateway → cache → return.
 *
 * Cache key:  pre_visit_brief:v1:{dealer_id}
 *   - "v1" lets us invalidate ALL briefs by bumping to v2 if we change the
 *     prompt or facts shape. No need to flush keys one by one.
 *
 * Cost guard:
 *   - 6h TTL means at most ~4 Claude calls per dealer per day per cache.
 *   - Force-refresh is rate-limited separately in Chunk E.
 */
class PreVisitBriefController extends Controller
{
    /** Cache version — bump to invalidate all cached briefs at once. */
    private const CACHE_VERSION = 'v1';

    /** TTL in seconds. 6 hours = 21600. */
    private const CACHE_TTL = 21600;

    /** Refresh lock — once a brief is generated, no force-refresh for 6h.
     *  Same as CACHE_TTL on purpose: after the cache expires, the next
     *  Generate call regenerates anyway, so a separate force-refresh window
     *  inside that period is the only thing this lock is protecting. */
    private const REFRESH_LOCK_S = 21600;

    /** Concurrency guard — max time we hold a lock during AI call (safety). */
    private const GENERATION_LOCK_TTL_S = 30;

    /** Concurrency guard — how long a second concurrent request waits for
     *  the first to finish before giving up. Cold AI call is ~2.5s, so 5s
     *  is enough for the second request to see the populated cache. */
    private const GENERATION_LOCK_WAIT_S = 5;

    public function __construct(
        private PreVisitBriefService $briefService,
        private AIGateway $aiGateway,
    ) {}

    /**
     * GET /api/dealer/{dealerId}/pre-visit-brief
     *
     * Query params:
     *   - refresh=1  → bypass cache (Chunk E will rate-limit this).
     */
    public function show(Request $request, int $dealerId): JsonResponse
    {
        // 1. Verify the dealer exists. Cheap guard against bad IDs / typos.
        $exists = DB::table('customers')->where('id', $dealerId)->exists();
        if (! $exists) {
            return response()->json([
                'status'  => false,
                'message' => 'Dealer not found.',
            ], 404);
        }

        $cacheKey = 'pre_visit_brief:' . self::CACHE_VERSION . ':' . $dealerId;
        $forceRefresh = $request->boolean('refresh');
        $cached = Cache::get($cacheKey);

        // 1a. Refresh-lock guard. If the rep clicked "Refresh" while the
        // existing brief is still inside its 6h lock window, refuse the
        // regeneration and return how many seconds remain.
        if ($forceRefresh && $cached && isset($cached['generated_at'])) {
            $age = time() - strtotime($cached['generated_at']);
            if ($age < self::REFRESH_LOCK_S) {
                return response()->json([
                    'status'         => false,
                    'message'        => 'Refresh locked. Try again later.',
                    'locked'         => true,
                    'locked_until_s' => self::REFRESH_LOCK_S - $age,
                    'cache_age_s'    => $age,
                ], 429);
            }
        }

        // 2. Cache hit path — return cached brief stamped with cached=true.
        if (! $forceRefresh && $cached) {
            $cached['cached']     = true;
            $cached['cache_age_s'] = isset($cached['generated_at'])
                ? max(0, time() - strtotime($cached['generated_at']))
                : null;
            // Tell client when refresh becomes available
            $cached['refresh_locked_until_s'] = isset($cached['cache_age_s'])
                ? max(0, self::REFRESH_LOCK_S - $cached['cache_age_s'])
                : 0;
            return response()->json($cached);
        }

        // 3. Cache miss path — gather facts, call AI, cache the result.
        //
        // Concurrency guard: if two requests for the same dealer race here
        // (rep double-tap), only ONE should make the AI call. We use an
        // atomic lock keyed by dealer. The losing request waits up to
        // GENERATION_LOCK_WAIT_S, then either picks up the now-cached brief
        // or returns a 202 telling the client to try again.
        $lockKey = 'pre_visit_brief_lock:' . self::CACHE_VERSION . ':' . $dealerId;
        $lock = Cache::lock($lockKey, self::GENERATION_LOCK_TTL_S);

        try {
            // block() blocks the request for up to N seconds waiting for the lock.
            // Throws LockTimeoutException if it can't acquire in time.
            $payload = $lock->block(self::GENERATION_LOCK_WAIT_S, function () use ($cacheKey, $dealerId, $request) {
                // We hold the lock now. Re-check cache: the request that
                // raced ahead of us may have already populated it, in which
                // case we skip the AI call entirely (the whole point).
                if ($alreadyCached = Cache::get($cacheKey)) {
                    $alreadyCached['cached']     = true;
                    $alreadyCached['cache_age_s'] = isset($alreadyCached['generated_at'])
                        ? max(0, time() - strtotime($alreadyCached['generated_at']))
                        : null;
                    $alreadyCached['refresh_locked_until_s'] = isset($alreadyCached['cache_age_s'])
                        ? max(0, self::REFRESH_LOCK_S - $alreadyCached['cache_age_s'])
                        : 0;
                    return $alreadyCached;
                }

                // Genuine cache miss — do the work.
                $facts = $this->briefService->getFacts(
                    dealerId: $dealerId,
                    userId: $request->user()?->id,
                );

                $aiResponse = $this->aiGateway->preVisitBrief($facts);

                $fresh = [
                    'status'                 => true,
                    'dealer_id'              => $dealerId,
                    'bullets'                => $aiResponse['bullets'] ?? [],
                    'suggestion'             => $aiResponse['suggestion'] ?? '',
                    'model_used'             => $aiResponse['model_used'] ?? null,
                    'generated_at'           => now()->toIso8601String(),
                    'cached'                 => false,
                    'elapsed_ms'             => $aiResponse['elapsed_ms'] ?? null,
                    'refresh_locked_until_s' => self::REFRESH_LOCK_S,
                ];

                Cache::put($cacheKey, $fresh, self::CACHE_TTL);
                return $fresh;
            });
        } catch (LockTimeoutException $e) {
            // First request is still running after our wait window. Don't
            // pile on with another AI call — let the client retry.
            Log::info('PreVisitBriefController: generation lock timeout', [
                'dealer_id' => $dealerId,
            ]);
            return response()->json([
                'status'  => false,
                'message' => 'Brief is being prepared. Try again in a moment.',
            ], 202);
        } catch (Throwable $e) {
            Log::error('PreVisitBriefController: failed to generate brief', [
                'dealer_id' => $dealerId,
                'error'     => $e->getMessage(),
            ]);
            return response()->json([
                'status'  => false,
                'message' => 'Could not generate brief right now.',
            ], 503);
        }

        return response()->json($payload);
    }
}
