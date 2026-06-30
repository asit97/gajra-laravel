<?php

namespace App\Jobs;

use App\Models\VisitReport;
use App\Models\VisitReportEnrichment;
use App\Services\AIGateway;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Queued job: takes a visit_report_id, calls the AI service, upserts a row
 * in visit_report_enrichments.
 *
 * Lifecycle (status column):
 *   pending   → row created up-front so we can always tell "I tried this"
 *   processing → set right before the HTTP call (helps debug stuck jobs)
 *   done      → gateway returned, row populated with parsed fields
 *   failed    → gateway threw; error message stored, will be retried per $tries
 *
 * Laravel's queue will retry automatically on uncaught exceptions up to
 * $tries times with $backoff seconds between attempts. We rethrow from
 * catch() so that happens — and ALSO persist the error string for the UI.
 */
class EnrichVisitReportJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Max attempts. 1st call + 2 retries. */
    public $tries = 3;

    /** Seconds between retries (applied by the queue worker). */
    public $backoff = 30;

    /** Kill switch: a single attempt shouldn't run more than 60s. */
    public $timeout = 60;

    /** @var int */
    private $visitReportId;

    public function __construct(int $visitReportId)
    {
        $this->visitReportId = $visitReportId;
    }

    /**
     * AIGateway is resolved from the container, so it can be swapped out
     * in tests via $this->app->instance(...).
     */
    public function handle(AIGateway $gateway): void
    {
        $report = VisitReport::find($this->visitReportId);
        if (!$report) {
            // The source row was deleted between dispatch and run. Nothing to do.
            Log::info('EnrichVisitReportJob: visit report missing, skipping', [
                'visit_report_id' => $this->visitReportId,
            ]);
            return;
        }

        // Upsert the enrichment row in 'processing' state. firstOrCreate is used so
        // that retries reuse the existing row rather than failing the unique constraint.
        $enrichment = VisitReportEnrichment::firstOrCreate(
            ['visit_report_id' => $report->id],
            ['status' => 'processing']
        );
        $enrichment->update(['status' => 'processing', 'error' => null]);

        try {
            // Resolve the retailer / distributor name through check_in so the AI
            // has real-world context. A report of "New dealer explain the protect"
            // becomes far more useful when Claude knows it was a visit to
            // "Arnachaal Agency (retailer)" rather than an anonymous blob of text.
            $report->loadMissing(['retailer', 'distributor', 'visittypename']);
            $payload = [
                'description'   => (string) $report->description,
                'report_title'  => $report->report_title ?: null,
                'visit_type'    => optional($report->visittypename)->type_name,
                'customer_name' => $report->customer_display_name,
                'customer_type' => strtolower($report->customer_kind), // 'retailer' | 'distributor' | 'customer'
            ];

            $response = $gateway->enrichVisit($payload);

            // Map EnrichVisitResponse (main.py) → DB columns. Any new fields
            // the Python service adds later stay accessible via raw_response.
            $nextDate = $response['next_action_hint']['inferred_date'] ?? null;

            $enrichment->update([
                'status'           => 'done',
                'competitors'      => $response['competitors_mentioned'] ?? [],
                'products'         => $response['products_mentioned'] ?? [],
                'signals'          => $response['signals'] ?? [],
                'quality_score'    => $response['quality_score'] ?? null,
                'sentiment'        => $response['sentiment'] ?? null,
                'language'         => $response['language_detected'] ?? null,
                'next_action_date' => $this->safeDate($nextDate),
                'raw_response'     => $response,
                'model'            => $response['model_used'] ?? null,
                'latency_ms'       => $response['_laravel_latency_ms']
                                        ?? $response['elapsed_ms']
                                        ?? null,
                'error'            => null,
            ]);

            Log::info('EnrichVisitReportJob: done', [
                'visit_report_id' => $report->id,
                'quality_score'   => $enrichment->quality_score,
            ]);
        } catch (Throwable $e) {
            // Persist the error so the UI/operator can see WHY it failed
            // without digging through log files.
            $enrichment->update([
                'status' => 'failed',
                'error'  => substr($e->getMessage(), 0, 2000),
            ]);

            Log::error('EnrichVisitReportJob: failed', [
                'visit_report_id' => $this->visitReportId,
                'attempt'         => $this->attempts(),
                'error'           => $e->getMessage(),
            ]);

            // Re-throw so Laravel's retry machinery kicks in.
            throw $e;
        }
    }

    /**
     * Terminal failure after all retries exhausted.
     * Row was already marked 'failed' in handle(); we just log the final state.
     */
    public function failed(Throwable $e): void
    {
        Log::error('EnrichVisitReportJob: FINAL failure after retries', [
            'visit_report_id' => $this->visitReportId,
            'error'           => $e->getMessage(),
        ]);
    }

    /**
     * Accept either a Y-m-d string or null. Anything malformed becomes null —
     * we'd rather drop a bad date than crash the whole enrichment.
     */
    private function safeDate(?string $raw): ?string
    {
        if (empty($raw)) {
            return null;
        }
        try {
            return \Carbon\Carbon::parse($raw)->toDateString();
        } catch (\Throwable $e) {
            return null;
        }
    }
}
