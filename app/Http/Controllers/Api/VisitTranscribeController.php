<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\AIGateway;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * VisitTranscribeController
 * --------------------------
 * Mobile-facing audio upload endpoint for the Voice → Visit Note feature.
 *
 * Flow:
 *   1. Mobile uploads m4a/aac voice note via multipart/form-data.
 *   2. We forward the bytes to the Python AI service (/transcribe-visit).
 *   3. Python: Sarvam Saaras → transcript → Claude → structured fields.
 *   4. We return the combined response so mobile can pre-fill the form.
 *
 * Cost guard: 8MB max upload (~5 min audio at AAC bitrates) — way more
 * than our 2-min UI cap, but blocks accidental mass uploads.
 */
class VisitTranscribeController extends Controller
{
    /** Max audio upload in MB. UI caps at 2 min; this is the hard server cap. */
    private const MAX_UPLOAD_MB = 8;

    public function __construct(
        private AIGateway $aiGateway,
    ) {}

    /**
     * POST /api/visit/transcribe
     *
     * multipart fields:
     *   - audio          (required, file)        — m4a/aac/wav/mp3
     *   - customer_name  (optional, string)      — context for AI
     *   - customer_type  (optional, string)      — 'dealer' / 'retailer' / etc.
     *   - visit_type     (optional, string)
     *   - language_code  (optional, default 'unknown') — BCP-47 e.g. 'hi-IN'
     */
    public function transcribe(Request $request): JsonResponse
    {
        // 1. Validate audio is present and within size budget.
        $request->validate([
            'audio'         => 'required|file|max:' . (self::MAX_UPLOAD_MB * 1024),
            'customer_name' => 'nullable|string|max:255',
            'customer_type' => 'nullable|string|max:64',
            'visit_type'    => 'nullable|string|max:64',
            'language_code' => 'nullable|string|max:16',
        ]);

        $file = $request->file('audio');
        if (! $file || ! $file->isValid()) {
            return response()->json([
                'status'  => false,
                'message' => 'Invalid audio file.',
            ], 400);
        }

        // 2. Forward to AI service.
        try {
            $result = $this->aiGateway->transcribeVisit(
                audioBytes: file_get_contents($file->getRealPath()),
                filename:   $file->getClientOriginalName() ?: ('audio.' . ($file->getClientOriginalExtension() ?: 'm4a')),
                context: [
                    'customer_name' => $request->input('customer_name'),
                    'customer_type' => $request->input('customer_type'),
                    'visit_type'    => $request->input('visit_type'),
                    'language_code' => $request->input('language_code', 'unknown'),
                ],
            );
        } catch (Throwable $e) {
            Log::error('VisitTranscribeController: failed', [
                'user_id' => $request->user()?->id,
                'error'   => $e->getMessage(),
            ]);
            return response()->json([
                'status'  => false,
                'message' => 'Could not transcribe audio. You can still type the visit note manually.',
            ], 503);
        }

        // 3. Shape response for mobile. We surface the AI's structured fields
        //    at the top level so mobile can map them straight to form inputs.
        $enriched = $result['enriched'] ?? [];
        return response()->json([
            'status'              => true,
            'transcript'          => $result['transcript'] ?? '',
            'language_code'       => $result['language_code'] ?? null,
            'language_probability'=> $result['language_probability'] ?? null,
            // AI-extracted fields (mirror /enrich-visit shape)
            'summary'             => $enriched['summary'] ?? null,
            'sentiment'           => $enriched['sentiment'] ?? null,
            'products_mentioned'  => $enriched['products_mentioned'] ?? [],
            'competitors_mentioned' => $enriched['competitors_mentioned'] ?? [],
            'signals'             => $enriched['signals'] ?? [],
            'next_action_date'    => $enriched['next_action_hint']['inferred_date'] ?? null,
            'next_action_text'    => $enriched['next_action_hint']['date_text'] ?? null,
            'needs_followup'      => $enriched['needs_followup'] ?? false,
            'quality_score'       => $enriched['quality_score'] ?? null,
            // Telemetry
            'transcribe_ms'       => $result['transcribe_ms'] ?? null,
            'enrich_ms'           => $result['enrich_ms'] ?? null,
            'sarvam_model'        => $result['sarvam_model'] ?? null,
            'claude_model'        => $result['claude_model'] ?? null,
        ]);
    }
}
