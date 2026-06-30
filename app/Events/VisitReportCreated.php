<?php

namespace App\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Fired whenever a new visit report is saved.
 *
 * Payload is just the visit_report_id — listeners that need the full row
 * should load it fresh from DB (the row might have been updated between
 * event dispatch and listener execution).
 *
 * Why a primitive id and not the model?
 *   - Events may be queued/serialized; models can go stale.
 *   - The source controller uses raw insertGetId(), so no Eloquent model
 *     instance exists at the call site anyway.
 */
class VisitReportCreated
{
    use Dispatchable, SerializesModels;

    /** @var int */
    public $visitReportId;

    public function __construct(int $visitReportId)
    {
        $this->visitReportId = $visitReportId;
    }
}
