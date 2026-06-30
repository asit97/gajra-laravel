<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class VisitReportEnrichment extends Model
{
    use HasFactory;

    protected $table = 'visit_report_enrichments';

    protected $fillable = [
        'visit_report_id',
        'status',
        'competitors',
        'products',
        'signals',
        'quality_score',
        'sentiment',
        'language',
        'next_action_date',
        'raw_response',
        'model',
        'latency_ms',
        'error',
    ];

    /**
     * Cast JSON columns to PHP arrays automatically on read,
     * and serialize arrays to JSON automatically on write.
     * next_action_date becomes a Carbon date instance.
     */
    protected $casts = [
        'competitors'      => 'array',
        'products'         => 'array',
        'signals'          => 'array',
        'raw_response'     => 'array',
        'next_action_date' => 'date',
    ];

    /**
     * Inverse relation back to the source visit report.
     */
    public function visitReport()
    {
        return $this->belongsTo(VisitReport::class, 'visit_report_id', 'id');
    }
}
