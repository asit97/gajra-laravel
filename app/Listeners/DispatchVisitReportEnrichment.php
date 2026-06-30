<?php

namespace App\Listeners;

use App\Events\VisitReportCreated;
use App\Jobs\EnrichVisitReportJob;

/**
 * Translates the VisitReportCreated domain event into an enrichment Job.
 *
 * Intentionally NOT queued itself — it's a 2-line pass-through. Only the
 * Job it dispatches runs on the queue worker. Keeping the listener
 * synchronous means the event dispatch never silently fails to enqueue.
 */
class DispatchVisitReportEnrichment
{
    public function handle(VisitReportCreated $event): void
    {
        EnrichVisitReportJob::dispatch($event->visitReportId);
    }
}
