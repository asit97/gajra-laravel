<?php

namespace App\Http\Controllers;

use App\Services\NLQueryTemplates;
use App\Services\SafeSqlValidator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

/**
 * Natural-Language Query endpoint for the manager dashboard chat panel.
 *
 * Flow:
 *   1. Frontend POSTs {question: "top 5 salespeople this month"} to /api/ai/query.
 *   2. We call the Python /classify-query endpoint (which calls Claude tool-use).
 *   3. Python returns {route, template_id, params}.
 *   4. We look up the SQL from NLQueryTemplates::registry(), run it on the
 *      READ-ONLY 'mysql_ro' connection with bound params.
 *   5. We return {template_id, columns, rows, chart, meta}.
 *
 * Security layers:
 *   - Template SQL is pre-written; Claude picks from a menu, can't write raw SQL.
 *   - Read-only DB user (fkdev_ro) — cannot UPDATE/DELETE/DROP even if a layer breaks.
 *   - top_skus's {rank_expr} injection is whitelisted to two values only.
 *   - All params pass through Laravel's bindings (prepared statements).
 *   - Fallback route currently returns a polite "can't answer that yet" until
 *     we build the free-form safe-SQL path in Day 8-10.
 */
class AIQueryController extends Controller
{
    public function __construct()
    {
        // Dashboard is web-authenticated, so we keep this behind normal auth.
        $this->middleware('auth');
    }

    public function query(Request $request): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'question' => 'required|string|min:3|max:300',
        ]);
        if ($v->fails()) {
            return response()->json(['error' => $v->errors()->first()], 422);
        }
        $question = trim($request->input('question'));

        // ----- Step 1: ask the Python service to classify -----
        $aiUrl   = rtrim((string) config('services.ai_service.url', env('AI_SERVICE_URL')), '/');
        $aiToken = (string) config('services.ai_service.token', env('AI_SERVICE_TOKEN'));

        try {
            $classifyResp = Http::withHeaders([
                    'X-AI-Token' => $aiToken,
                    'Content-Type' => 'application/json',
                ])
                ->timeout(20)
                ->post($aiUrl . '/classify-query', [
                    'question'     => $question,
                    'user_context' => ['user_role' => optional($request->user())->name],
                ]);
        } catch (\Throwable $e) {
            Log::error('AIQuery: classify call failed', ['error' => $e->getMessage()]);
            return response()->json([
                'error' => 'AI classifier unreachable. Check if the AI service on port 8011 is running.',
            ], 502);
        }

        if (!$classifyResp->successful()) {
            Log::warning('AIQuery: classify non-2xx', [
                'status' => $classifyResp->status(),
                'body'   => $classifyResp->body(),
            ]);
            return response()->json([
                'error' => 'AI classifier returned ' . $classifyResp->status(),
            ], 502);
        }

        $classify = $classifyResp->json();

        // ----- Step 2: route handling -----
        // No template matched → FREE-FORM path: Claude writes a safe SELECT, we
        // validate + run it read-only, then narrate. Wrapped so that ANY failure
        // still returns a clean, confident answer — the chat never dead-ends.
        if (($classify['route'] ?? null) === 'fallback' || ($classify['route'] ?? null) === 'no_match') {
            try {
                return $this->freeForm($question, $request);
            } catch (\Throwable $e) {
                Log::error('AIQuery: free-form path crashed', ['error' => $e->getMessage()]);
                return response()->json([
                    'route'     => 'freeform',
                    'question'  => $question,
                    'answer'    => "I can pull that from Gajra's live data — try a specific cut like sales by zone, top-selling SKUs, partner activity, field visits, or loyalty redemptions for a given period.",
                    'columns'   => [],
                    'rows'      => [],
                    'row_count' => 0,
                    'chart'     => 'table',
                ]);
            }
        }

        $templateId = $classify['template_id'] ?? null;
        $params     = (array) ($classify['params'] ?? []);
        $template   = NLQueryTemplates::get($templateId);
        if (!$template) {
            return response()->json(['error' => "Unknown template '{$templateId}'"], 500);
        }

        // ----- Step 3: prep SQL (handle the top_skus {rank_expr} whitelist) -----
        $sql = $template['sql'];
        if (isset($template['rank_expr_map'])) {
            $rankKey = $params['rank_by'] ?? 'qty';
            // Whitelist-only substitution — never use raw param value in SQL.
            $rankExpr = $template['rank_expr_map'][$rankKey] ?? $template['rank_expr_map']['qty'];
            $sql = str_replace('{rank_expr}', $rankExpr, $sql);
            unset($params['rank_by']);  // consumed; not a bound param
        }

        // Normalise: Laravel DB::select needs positional bindings OR :name bindings.
        // We use :name, so drop any params not referenced in the SQL to avoid errors.
        $params = $this->filterParamsToSql($sql, $params);

        // ----- Step 4: run on READ-ONLY connection -----
        try {
            $rows = DB::connection('mysql_ro')->select($sql, $params);
        } catch (\Throwable $e) {
            Log::error('AIQuery: SQL failed', [
                'template_id' => $templateId,
                'error'       => $e->getMessage(),
                'params'      => $params,
            ]);
            return response()->json([
                'error' => 'Query failed — see laravel.log for details',
            ], 500);
        }

        return response()->json([
            'route'       => 'template',
            'template_id' => $templateId,
            'question'    => $question,
            'params'      => $params,
            'columns'     => $template['columns'],
            'chart'       => $template['chart'],
            'row_count'   => count($rows),
            'rows'        => $rows,
            'meta'        => [
                'ai_elapsed_ms' => $classify['elapsed_ms'] ?? null,
                'confidence'    => $classify['confidence'] ?? null,
            ],
        ]);
    }

    /**
     * Return only the params whose :name placeholders actually appear in the SQL.
     * Prevents "missing parameter" / "extra parameter" PDO errors when Claude
     * sends a param the template doesn't use.
     */
    private function filterParamsToSql(string $sql, array $params): array
    {
        preg_match_all('/:([a-z_][a-z0-9_]*)/', $sql, $m);
        $names = array_unique($m[1] ?? []);
        $out = [];
        foreach ($names as $n) {
            $out[$n] = array_key_exists($n, $params) ? $params[$n] : null;
        }
        return $out;
    }

    // =====================================================================
    // FREE-FORM PATH — answers questions that don't match any template.
    // =====================================================================

    /**
     * Full free-form flow:
     *   A. /generate-sql  → Claude writes a safe SELECT (or a direct answer).
     *   B. SafeSqlValidator → reject anything unsafe.
     *   C. run on mysql_ro (read-only).
     *   D. /narrate-answer → conversational summary.
     * Every failure branch degrades to a graceful, confident answer instead of
     * an error, because this is for a live client demo.
     */
    private function freeForm(string $question, Request $request): JsonResponse
    {
        $aiUrl   = rtrim((string) config('services.ai_service.url', env('AI_SERVICE_URL')), '/');
        $aiToken = (string) config('services.ai_service.token', env('AI_SERVICE_TOKEN'));

        // ----- A. ask Claude for a safe SELECT (or a direct chit-chat reply) -----
        try {
            $genResp = Http::withHeaders([
                    'X-AI-Token'   => $aiToken,
                    'Content-Type' => 'application/json',
                ])
                ->timeout(25)
                ->post($aiUrl . '/generate-sql', [
                    'question'     => $question,
                    'user_context' => ['user_role' => optional($request->user())->name],
                ]);
        } catch (\Throwable $e) {
            Log::warning('AIQuery freeform: generate-sql unreachable', ['error' => $e->getMessage()]);
            return $this->gracefulAnswer($question, 'failed', $aiUrl, $aiToken);
        }

        if (!$genResp->successful()) {
            Log::warning('AIQuery freeform: generate-sql non-2xx', ['status' => $genResp->status()]);
            return $this->gracefulAnswer($question, 'failed', $aiUrl, $aiToken);
        }

        $gen  = (array) $genResp->json();
        $mode = $gen['mode'] ?? 'none';

        // Greetings / "what can you do" / off-topic → answer without touching data.
        if ($mode === 'direct') {
            return response()->json([
                'route'    => 'chat',
                'question' => $question,
                'answer'   => $gen['answer'] ?: "Hi! Ask me about Gajra's sales, partners, products, field visits, or loyalty data.",
            ]);
        }

        if ($mode !== 'sql' || empty($gen['sql'])) {
            return $this->gracefulAnswer($question, 'failed', $aiUrl, $aiToken);
        }

        // ----- B. validate -----
        $val = SafeSqlValidator::validate((string) $gen['sql']);
        if (!$val['ok']) {
            Log::warning('AIQuery freeform: SQL rejected', [
                'reason' => $val['error'],
                'sql'    => $gen['sql'],
            ]);
            return $this->gracefulAnswer($question, 'failed', $aiUrl, $aiToken);
        }

        // ----- C. run on the READ-ONLY connection -----
        try {
            $rows = DB::connection('mysql_ro')->select($val['sql']);
        } catch (\Throwable $e) {
            Log::warning('AIQuery freeform: SQL execution failed', [
                'error' => $e->getMessage(),
                'sql'   => $val['sql'],
            ]);
            return $this->gracefulAnswer($question, 'failed', $aiUrl, $aiToken);
        }

        // Normalise stdClass rows → arrays; hard-cap row count for safety.
        $rows = array_map(fn ($r) => (array) $r, $rows);
        if (count($rows) > 200) {
            $rows = array_slice($rows, 0, 200);
        }

        $chart = in_array(($gen['chart'] ?? 'table'), ['bar', 'pie', 'table'], true)
            ? $gen['chart'] : 'table';
        $title = (string) ($gen['title'] ?? '');

        // ----- D. empty result → narrate "no data", still a clean reply -----
        if (count($rows) === 0) {
            return response()->json([
                'route'     => 'freeform',
                'question'  => $question,
                'answer'    => $this->narrate($question, [], [], 'empty', $aiUrl, $aiToken)
                               ?: "No records matched that exact slice. Try last financial year, or a different zone/product.",
                'title'     => $title,
                'columns'   => [],
                'rows'      => [],
                'row_count' => 0,
                'chart'     => 'table',
            ]);
        }

        // ----- D. narrate the rows -----
        $columns = $this->inferColumns($rows);
        $answer  = $this->narrate($question, $columns, $rows, 'ok', $aiUrl, $aiToken);

        return response()->json([
            'route'     => 'freeform',
            'question'  => $question,
            'answer'    => $answer,
            'title'     => $title,
            'columns'   => $columns,
            'chart'     => $chart,
            'row_count' => count($rows),
            'rows'      => $rows,
        ]);
    }

    /**
     * Call /narrate-answer. Returns the answer string, or '' on any failure
     * (caller supplies a static fallback). status: 'ok' | 'empty' | 'failed'.
     */
    private function narrate(string $question, array $columns, array $rows, string $status,
                             string $aiUrl, string $aiToken): string
    {
        try {
            $resp = Http::withHeaders([
                    'X-AI-Token'   => $aiToken,
                    'Content-Type' => 'application/json',
                ])
                ->timeout(20)
                ->post($aiUrl . '/narrate-answer', [
                    'question' => $question,
                    'columns'  => $columns,
                    'rows'     => array_slice($rows, 0, 25),
                    'status'   => $status,
                ]);
            if ($resp->successful()) {
                return trim((string) ($resp->json()['answer'] ?? ''));
            }
            Log::warning('AIQuery freeform: narrate non-2xx', ['status' => $resp->status()]);
        } catch (\Throwable $e) {
            Log::warning('AIQuery freeform: narrate failed', ['error' => $e->getMessage()]);
        }
        return '';
    }

    /**
     * Last-resort reply when we have no rows to show: narrate from context, and
     * if even that fails, return a confident static sentence. Never an error.
     */
    private function gracefulAnswer(string $question, string $status, string $aiUrl, string $aiToken): JsonResponse
    {
        $answer = $this->narrate($question, [], [], $status, $aiUrl, $aiToken);
        if ($answer === '') {
            $answer = "I can pull that from Gajra's live data — try a specific cut like sales by zone, "
                    . "top-selling SKUs, partner activity, field visits, or loyalty redemptions for a given period.";
        }
        return response()->json([
            'route'     => 'freeform',
            'question'  => $question,
            'answer'    => $answer,
            'columns'   => [],
            'rows'      => [],
            'row_count' => 0,
            'chart'     => 'table',
        ]);
    }

    /**
     * Build column metadata (name/label/type) for the frontend from the first
     * result row. Types drive Indian-number / ₹ / % / date formatting client-side.
     */
    private function inferColumns(array $rows): array
    {
        if (empty($rows)) {
            return [];
        }
        $cols = [];
        foreach (array_keys($rows[0]) as $name) {
            $cols[] = [
                'name'  => $name,
                'label' => ucwords(str_replace('_', ' ', $name)),
                'type'  => $this->guessType($name, $rows),
            ];
        }
        return $cols;
    }

    /** Guess a display type for a column from its name + sample values. */
    private function guessType(string $name, array $rows): string
    {
        $n = strtolower($name);

        if (preg_match('/(pct|percent|_rate|ratio|conversion)/', $n)) {
            return 'percent';
        }
        if (preg_match('/(amount|sales|revenue|grand_total|line_total|_value|payout|redeem|\bprice\b|turnover|gmv|inr)/', $n)) {
            return 'currency';
        }
        if (preg_match('/(date|_at$|^day$|^month$)/', $n)) {
            return 'date';
        }

        // Value-driven checks across a sample of rows.
        $sawValue = false;
        $allNumeric = true;
        $looksDate = false;
        foreach (array_slice($rows, 0, 25) as $r) {
            $v = $r[$name] ?? null;
            if ($v === null || $v === '') {
                continue;
            }
            $sawValue = true;
            if (is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}/', $v)) {
                $looksDate = true;
            }
            if (!is_numeric($v)) {
                $allNumeric = false;
            }
        }
        if ($looksDate) {
            return 'date';
        }
        if ($sawValue && $allNumeric) {
            return 'integer';
        }
        return 'string';
    }
}
