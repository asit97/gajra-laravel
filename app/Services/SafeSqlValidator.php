<?php

namespace App\Services;

/**
 * Hard safety gate for Claude-generated SQL (the free-form chat path).
 *
 * Claude is *asked* to produce a safe read-only SELECT, but we NEVER trust that.
 * This validator is the enforcement layer. Combined with the read-only DB user
 * (fkdev_ro, which physically cannot write), it is the security boundary.
 *
 * A query is accepted ONLY if ALL of these hold:
 *   1. It is a single statement (no stacked queries via ';').
 *   2. It contains no SQL comments ( --, #, slash-star ) — comments can hide payloads.
 *   3. It begins with SELECT or WITH.
 *   4. It contains no write / DDL / admin keyword (INSERT, UPDATE, DROP, ...).
 *   5. Every table it reads (the identifier after FROM / JOIN) is one of the 8
 *      whitelisted views — OR a CTE name defined in the same query's WITH clause.
 *
 * On success we also guarantee a LIMIT (appended if Claude forgot one) so a
 * runaway query can't return the whole table.
 *
 * Usage:
 *   $res = SafeSqlValidator::validate($sql);
 *   if (!$res['ok']) { ...fall back... }
 *   $safeSql = $res['sql'];   // normalised, LIMIT-guaranteed
 */
class SafeSqlValidator
{
    /** The ONLY tables the free-form path may read. Keep in sync with the view migrations. */
    public const ALLOWED_VIEWS = [
        'v_orders_enriched',
        'v_order_details_enriched',
        'v_visits_enriched',
        'v_scans_enriched',
        'v_customers_enriched',
        'v_products_enriched',
        'v_beats_enriched',
        'v_redemptions_enriched',
    ];

    /** Words that must never appear (write/DDL/admin/file). Matched as whole words. */
    private const FORBIDDEN = [
        'INSERT', 'UPDATE', 'DELETE', 'DROP', 'ALTER', 'CREATE', 'REPLACE',
        'TRUNCATE', 'GRANT', 'REVOKE', 'RENAME', 'LOCK', 'UNLOCK', 'CALL',
        'EXECUTE', 'EXEC', 'HANDLER', 'LOAD', 'INTO', 'SET', 'USE', 'MERGE',
    ];

    private const DEFAULT_LIMIT = 100;

    /**
     * @return array{ok: bool, sql: string, error: string}
     */
    public static function validate(string $sql): array
    {
        $fail = fn (string $why) => ['ok' => false, 'sql' => '', 'error' => $why];

        $sql = trim($sql);
        if ($sql === '') {
            return $fail('empty SQL');
        }

        // Strip a single trailing semicolon (+ whitespace), then forbid any other ';'
        // anywhere — that would mean a second, stacked statement.
        $sql = rtrim($sql);
        $sql = preg_replace('/;\s*$/', '', $sql);
        if (strpos($sql, ';') !== false) {
            return $fail('multiple statements are not allowed');
        }

        // No comments — they can smuggle keywords past a naive reader.
        if (strpos($sql, '--') !== false || strpos($sql, '#') !== false || strpos($sql, '/*') !== false) {
            return $fail('SQL comments are not allowed');
        }

        // Must be a read query.
        if (!preg_match('/^\s*(SELECT|WITH)\b/i', $sql)) {
            return $fail('only SELECT / WITH queries are allowed');
        }

        // Whole-word forbidden-keyword scan. \b handles snake_case columns safely
        // (e.g. "created_date" does NOT match \bCREATE\b because of the trailing word char).
        foreach (self::FORBIDDEN as $kw) {
            if (preg_match('/\b' . $kw . '\b/i', $sql)) {
                return $fail("forbidden keyword: {$kw}");
            }
        }

        // Collect CTE names declared in a WITH clause: "WITH foo AS (", ", bar AS (".
        // These are valid FROM/JOIN targets in addition to the whitelisted views.
        $cteNames = [];
        if (preg_match_all('/([a-zA-Z_][a-zA-Z0-9_]*)\s+AS\s*\(/i', $sql, $cm)) {
            foreach ($cm[1] as $name) {
                $cteNames[strtolower($name)] = true;
            }
        }

        // Every FROM/JOIN target must be a whitelisted view or a CTE.
        // (Subqueries like "FROM (SELECT ...)" are NOT matched here because the
        // token after FROM is "(", not an identifier — their inner FROM is what
        // gets checked, which is exactly what we want.)
        if (preg_match_all('/\b(?:FROM|JOIN)\s+`?([a-zA-Z_][a-zA-Z0-9_]*)`?/i', $sql, $tm)) {
            $allowed = array_map('strtolower', self::ALLOWED_VIEWS);
            foreach ($tm[1] as $target) {
                $t = strtolower($target);
                if (!in_array($t, $allowed, true) && !isset($cteNames[$t])) {
                    return $fail("table not allowed: {$target}");
                }
            }
        } else {
            // A SELECT with no FROM (e.g. "SELECT 1") is harmless but useless here.
            return $fail('query reads no whitelisted view');
        }

        // Guarantee a LIMIT. If Claude already wrote one, trust it; otherwise cap.
        if (!preg_match('/\bLIMIT\s+\d+/i', $sql)) {
            $sql .= ' LIMIT ' . self::DEFAULT_LIMIT;
        }

        return ['ok' => true, 'sql' => $sql, 'error' => ''];
    }
}
