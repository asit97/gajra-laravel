<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use RuntimeException;

/**
 * Thin PHP wrapper around the Python ai-service microservice.
 *
 * Responsibilities:
 *   - Build the request payload in the exact shape main.py expects.
 *   - Call POST {AI_SERVICE_URL}/enrich-visit with the X-AI-Token header.
 *   - Return the parsed response array, or throw on failure.
 *   - Log every outcome so Laravel is not a black box when things go wrong.
 *
 * NOT responsibilities:
 *   - Retrying forever — that's the queue job's concern (EnrichVisitReportJob).
 *   - Writing to the DB — the job writes to visit_report_enrichments.
 *   - Deciding whether to enrich — the listener decides.
 */
class AIGateway
{
    /** @var string */
    private $url;

    /** @var string|null */
    private $token;

    /** @var int */
    private $timeout;

    public function __construct()
    {
        $this->url     = rtrim((string) config('services.ai_service.url'), '/');
        $this->token   = config('services.ai_service.token');
        $this->timeout = (int) config('services.ai_service.timeout', 30);
    }

    /**
     * Send a visit report to the AI service for enrichment.
     *
     * @param array $payload Keys matching EnrichVisitRequest in main.py:
     *                       - description   (required)
     *                       - report_title  (optional)
     *                       - visit_type    (optional)
     *                       - customer_name (optional)
     *                       - customer_type (optional)
     *
     * @return array Parsed JSON response. Keys match EnrichVisitResponse in main.py.
     *
     * @throws RuntimeException on any non-2xx, connection error, or malformed JSON.
     */
    public function enrichVisit(array $payload): array
    {
        if (empty($payload['description'])) {
            throw new RuntimeException('AIGateway: description is required.');
        }

        if (empty($this->token)) {
            throw new RuntimeException('AIGateway: AI_SERVICE_TOKEN is not configured.');
        }

        $endpoint = $this->url . '/enrich-visit';
        $startedAt = microtime(true);

        try {
            $response = Http::withHeaders([
                    'X-AI-Token'   => $this->token,
                    'Content-Type' => 'application/json',
                ])
                ->timeout($this->timeout)
                // Retry once on connection failure only. Do NOT retry 4xx/5xx —
                // those are deterministic and we don't want double-billing the API.
                ->retry(2, 250, function ($exception) {
                    return $exception instanceof ConnectionException;
                }, false)
                ->post($endpoint, $payload);
        } catch (ConnectionException $e) {
            Log::error('AIGateway: connection failed', [
                'endpoint' => $endpoint,
                'error'    => $e->getMessage(),
            ]);
            throw new RuntimeException('AI service unreachable: ' . $e->getMessage(), 0, $e);
        }

        $latencyMs = (int) round((microtime(true) - $startedAt) * 1000);

        if ($response->failed()) {
            Log::warning('AIGateway: non-2xx response', [
                'endpoint'   => $endpoint,
                'status'     => $response->status(),
                'body'       => $response->body(),
                'latency_ms' => $latencyMs,
            ]);
            throw new RuntimeException(
                'AI service returned HTTP ' . $response->status() . ': ' . $response->body()
            );
        }

        $data = $response->json();
        if (!is_array($data)) {
            Log::error('AIGateway: malformed JSON response', [
                'endpoint' => $endpoint,
                'body'     => $response->body(),
            ]);
            throw new RuntimeException('AI service returned non-JSON response.');
        }

        // Stamp our own measured latency alongside the service's self-reported one.
        // The two can differ (network + TLS + PHP overhead vs pure Python time).
        $data['_laravel_latency_ms'] = $latencyMs;

        Log::info('AIGateway: enrichment ok', [
            'endpoint'      => $endpoint,
            'latency_ms'    => $latencyMs,
            'elapsed_ms'    => $data['elapsed_ms'] ?? null,
            'quality_score' => $data['quality_score'] ?? null,
            'model_used'    => $data['model_used'] ?? null,
        ]);

        return $data;
    }

    /**
     * Send dealer facts to the AI service for a pre-visit brief.
     *
     * @param array $facts Output of PreVisitBriefService::getFacts() — the
     *                     full facts array (dealer/last_visit/last_order/...).
     *
     * @return array Parsed response with keys:
     *               - bullets    (string[])
     *               - suggestion (string)
     *               - model_used (string)
     *               - elapsed_ms (int)
     *
     * @throws RuntimeException on any non-2xx, connection error, or malformed JSON.
     */
    public function preVisitBrief(array $facts): array
    {
        if (empty($this->token)) {
            throw new RuntimeException('AIGateway: AI_SERVICE_TOKEN is not configured.');
        }

        $endpoint = $this->url . '/pre-visit-brief';
        $startedAt = microtime(true);

        try {
            $response = Http::withHeaders([
                    'X-AI-Token'   => $this->token,
                    'Content-Type' => 'application/json',
                ])
                ->timeout($this->timeout)
                ->retry(2, 250, function ($exception) {
                    return $exception instanceof ConnectionException;
                }, false)
                ->post($endpoint, ['facts' => $facts]);
        } catch (ConnectionException $e) {
            Log::error('AIGateway: pre-visit-brief connection failed', [
                'endpoint' => $endpoint,
                'error'    => $e->getMessage(),
            ]);
            throw new RuntimeException('AI service unreachable: ' . $e->getMessage(), 0, $e);
        }

        $latencyMs = (int) round((microtime(true) - $startedAt) * 1000);

        if ($response->failed()) {
            Log::warning('AIGateway: pre-visit-brief non-2xx response', [
                'endpoint'   => $endpoint,
                'status'     => $response->status(),
                'body'       => $response->body(),
                'latency_ms' => $latencyMs,
            ]);
            throw new RuntimeException(
                'AI service returned HTTP ' . $response->status() . ': ' . $response->body()
            );
        }

        $data = $response->json();
        if (!is_array($data)) {
            throw new RuntimeException('AI service returned non-JSON response.');
        }

        $data['_laravel_latency_ms'] = $latencyMs;

        Log::info('AIGateway: pre-visit-brief ok', [
            'latency_ms' => $latencyMs,
            'elapsed_ms' => $data['elapsed_ms'] ?? null,
            'model_used' => $data['model_used'] ?? null,
        ]);

        return $data;
    }

    /**
     * Send candidate dealers to the AI service for ranking.
     *
     * @param array $payload Output of FocusedCustomersService::getCandidates() —
     *                       has city_id, candidates[], tour flags, etc.
     *
     * @return array Parsed response with keys:
     *               - ranked     (list of {customer_id, priority, objective, primary_signal})
     *               - model_used (string)
     *               - elapsed_ms (int)
     *
     * @throws RuntimeException on any non-2xx, connection error, or malformed JSON.
     */
    public function focusedCustomers(array $payload): array
    {
        if (empty($this->token)) {
            throw new RuntimeException('AIGateway: AI_SERVICE_TOKEN is not configured.');
        }

        $endpoint = $this->url . '/focused-customers';
        $startedAt = microtime(true);

        try {
            $response = Http::withHeaders([
                    'X-AI-Token'   => $this->token,
                    'Content-Type' => 'application/json',
                ])
                // The AI call ranks 25 candidates — slightly slower than the
                // single-dealer brief. Bump the per-request timeout headroom.
                ->timeout(max($this->timeout, 60))
                ->retry(2, 250, function ($exception) {
                    return $exception instanceof ConnectionException;
                }, false)
                ->post($endpoint, ['payload' => $payload]);
        } catch (ConnectionException $e) {
            Log::error('AIGateway: focused-customers connection failed', [
                'endpoint' => $endpoint,
                'error'    => $e->getMessage(),
            ]);
            throw new RuntimeException('AI service unreachable: ' . $e->getMessage(), 0, $e);
        }

        $latencyMs = (int) round((microtime(true) - $startedAt) * 1000);

        if ($response->failed()) {
            Log::warning('AIGateway: focused-customers non-2xx response', [
                'endpoint'   => $endpoint,
                'status'     => $response->status(),
                'body'       => $response->body(),
                'latency_ms' => $latencyMs,
            ]);
            throw new RuntimeException(
                'AI service returned HTTP ' . $response->status() . ': ' . $response->body()
            );
        }

        $data = $response->json();
        if (!is_array($data)) {
            throw new RuntimeException('AI service returned non-JSON response.');
        }

        $data['_laravel_latency_ms'] = $latencyMs;

        Log::info('AIGateway: focused-customers ok', [
            'latency_ms'    => $latencyMs,
            'elapsed_ms'    => $data['elapsed_ms'] ?? null,
            'model_used'    => $data['model_used'] ?? null,
            'ranked_count'  => is_array($data['ranked'] ?? null) ? count($data['ranked']) : null,
        ]);

        return $data;
    }

    /**
     * Send audio bytes to the AI service for transcription + structuring.
     * Used by /api/visit/transcribe (V3) — mobile uploads voice note here.
     *
     * @param string $audioBytes  Raw audio bytes (m4a/aac/wav/mp3)
     * @param string $filename    Original filename (used for content-type sniffing)
     * @param array  $context     Optional context: customer_name, customer_type, visit_type
     *
     * @return array {transcript, language_code, enriched, transcribe_ms, enrich_ms, ...}
     *
     * @throws RuntimeException on any failure (mobile gets a clean 503).
     */
    public function transcribeVisit(string $audioBytes, string $filename, array $context = []): array
    {
        if (empty($this->token)) {
            throw new RuntimeException('AIGateway: AI_SERVICE_TOKEN is not configured.');
        }
        if (empty($audioBytes)) {
            throw new RuntimeException('AIGateway: empty audio payload.');
        }

        $endpoint = $this->url . '/transcribe-visit';
        $startedAt = microtime(true);

        try {
            // Sarvam can be slow on cold-start (~5-7s), so generous timeout.
            $response = Http::withHeaders([
                    'X-AI-Token' => $this->token,
                ])
                ->timeout(90)
                ->retry(2, 500, function ($exception) {
                    return $exception instanceof ConnectionException;
                }, false)
                ->attach('audio', $audioBytes, $filename, [
                    'Content-Type' => $this->guessAudioContentType($filename),
                ])
                ->post($endpoint, array_filter([
                    'customer_name' => $context['customer_name'] ?? null,
                    'customer_type' => $context['customer_type'] ?? null,
                    'visit_type'    => $context['visit_type'] ?? null,
                    'language_code' => $context['language_code'] ?? 'unknown',
                ]));
        } catch (ConnectionException $e) {
            Log::error('AIGateway: transcribe-visit connection failed', [
                'endpoint' => $endpoint,
                'error'    => $e->getMessage(),
            ]);
            throw new RuntimeException('AI service unreachable: ' . $e->getMessage(), 0, $e);
        }

        $latencyMs = (int) round((microtime(true) - $startedAt) * 1000);

        if ($response->failed()) {
            Log::warning('AIGateway: transcribe-visit non-2xx', [
                'status'     => $response->status(),
                'body'       => mb_substr($response->body(), 0, 500),
                'latency_ms' => $latencyMs,
            ]);
            throw new RuntimeException(
                'AI service returned HTTP ' . $response->status() . ': ' . mb_substr($response->body(), 0, 300)
            );
        }

        $data = $response->json();
        if (!is_array($data)) {
            throw new RuntimeException('AI service returned non-JSON response.');
        }

        $data['_laravel_latency_ms'] = $latencyMs;

        Log::info('AIGateway: transcribe-visit ok', [
            'latency_ms'      => $latencyMs,
            'transcribe_ms'   => $data['transcribe_ms'] ?? null,
            'enrich_ms'       => $data['enrich_ms'] ?? null,
            'language_code'   => $data['language_code'] ?? null,
            'transcript_len'  => isset($data['transcript']) ? mb_strlen($data['transcript']) : 0,
        ]);

        return $data;
    }

    /** Best-effort MIME guess from filename extension. */
    private function guessAudioContentType(string $filename): string
    {
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        return match ($ext) {
            'm4a', 'aac', 'mp4' => 'audio/mp4',
            'wav'               => 'audio/wav',
            'mp3'               => 'audio/mpeg',
            'ogg', 'opus'       => 'audio/ogg',
            'flac'              => 'audio/flac',
            'webm'              => 'audio/webm',
            default             => 'application/octet-stream',
        };
    }
}
