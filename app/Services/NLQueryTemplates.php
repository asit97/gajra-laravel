<?php

namespace App\Services;

/**
 * Mirror of ai-service/query_templates.py (Tier A) kept in PHP so Laravel can
 * look up the SQL for a template_id and run it with the provided params.
 *
 * Only the SQL strings live here — the parameter schemas live in the Python
 * side because that's where Claude picks a template + fills params. Laravel's
 * job is narrower: given {template_id, params}, run the SQL and return rows.
 *
 * Keep this in sync with ai-service/query_templates.py. If we add a template
 * in Python, add its SQL here. (Future: generate this file from the Python
 * registry via an artisan command.)
 */
class NLQueryTemplates
{
    /**
     * Map of template_id → ['sql' => string, 'chart' => string, 'columns' => array].
     * The SQL uses :named placeholders (compatible with Laravel DB::select binding).
     */
    public static function registry(): array
    {
        return [
            'daily_top_salesperson' => [
                'chart'   => 'bar',
                'columns' => [
                    ['name' => 'user_name',   'label' => 'Salesperson', 'type' => 'string'],
                    ['name' => 'user_zone',   'label' => 'Zone',        'type' => 'string'],
                    ['name' => 'orders',      'label' => 'Orders',      'type' => 'integer'],
                    ['name' => 'total_value', 'label' => 'Sales (₹)',   'type' => 'currency'],
                ],
                'sql' => "
                    SELECT user_id, user_name, user_zone,
                           COUNT(*)                AS orders,
                           ROUND(SUM(grand_total)) AS total_value
                    FROM v_orders_enriched
                    WHERE order_date BETWEEN :start_date AND :end_date
                      AND (:zone IS NULL OR user_zone = :zone)
                    GROUP BY user_id, user_name, user_zone
                    ORDER BY total_value DESC
                    LIMIT :limit
                ",
            ],

            'zone_leaderboard' => [
                'chart'   => 'bar',
                'columns' => [
                    ['name' => 'zone',        'label' => 'Zone',        'type' => 'string'],
                    ['name' => 'orders',      'label' => 'Orders',      'type' => 'integer'],
                    ['name' => 'total_value', 'label' => 'Sales (₹)',   'type' => 'currency'],
                    ['name' => 'active_reps', 'label' => 'Active reps', 'type' => 'integer'],
                ],
                'sql' => "
                    SELECT IFNULL(user_zone, '(unassigned)') AS zone,
                           COUNT(*)                          AS orders,
                           ROUND(SUM(grand_total))           AS total_value,
                           COUNT(DISTINCT user_id)           AS active_reps
                    FROM v_orders_enriched
                    WHERE order_date BETWEEN :start_date AND :end_date
                    GROUP BY user_zone
                    ORDER BY total_value DESC
                    LIMIT :limit
                ",
            ],

            'conversion_rate' => [
                'chart'   => 'table',
                'columns' => [
                    ['name' => 'salesperson',    'label' => 'Salesperson',  'type' => 'string'],
                    ['name' => 'user_zone',      'label' => 'Zone',         'type' => 'string'],
                    ['name' => 'visits',         'label' => 'Visits',       'type' => 'integer'],
                    ['name' => 'orders',         'label' => 'Orders',       'type' => 'integer'],
                    ['name' => 'conversion_pct', 'label' => 'Conversion %', 'type' => 'percent'],
                ],
                'sql' => "
                    SELECT u.id AS user_id, u.name AS salesperson, u.zone AS user_zone,
                           IFNULL(v.visit_count, 0) AS visits,
                           IFNULL(o.order_count, 0) AS orders,
                           ROUND(100.0 * IFNULL(o.order_count, 0)
                                 / NULLIF(v.visit_count, 0), 1) AS conversion_pct
                    FROM users u
                    LEFT JOIN (SELECT user_id, COUNT(*) AS visit_count FROM v_visits_enriched
                               WHERE visit_date BETWEEN :start_date AND :end_date
                               GROUP BY user_id) v ON v.user_id = u.id
                    LEFT JOIN (SELECT user_id, COUNT(*) AS order_count FROM v_orders_enriched
                               WHERE order_date BETWEEN :start_date AND :end_date
                               GROUP BY user_id) o ON o.user_id = u.id
                    WHERE u.id BETWEEN 1 AND 94
                      AND IFNULL(v.visit_count, 0) >= :min_visits
                    ORDER BY conversion_pct DESC
                    LIMIT :limit
                ",
            ],

            'silent_reps' => [
                'chart'   => 'table',
                'columns' => [
                    ['name' => 'salesperson', 'label' => 'Salesperson',       'type' => 'string'],
                    ['name' => 'user_zone',   'label' => 'Zone',              'type' => 'string'],
                    ['name' => 'visit_count', 'label' => 'Visits (no order)', 'type' => 'integer'],
                ],
                'sql' => "
                    SELECT u.id AS user_id, u.name AS salesperson, u.zone AS user_zone,
                           v.visit_count
                    FROM users u
                    JOIN (SELECT user_id, COUNT(*) AS visit_count FROM v_visits_enriched
                          WHERE visit_date BETWEEN :start_date AND :end_date
                          GROUP BY user_id) v ON v.user_id = u.id
                    LEFT JOIN (SELECT DISTINCT user_id FROM v_orders_enriched
                               WHERE order_date BETWEEN :start_date AND :end_date) o ON o.user_id = u.id
                    WHERE o.user_id IS NULL
                    ORDER BY v.visit_count DESC
                    LIMIT :limit
                ",
            ],

            // top_skus has a {rank_expr} placeholder that we substitute from
            // the :rank_by param BEFORE binding. Values restricted to 'qty'|'value'.
            'top_skus' => [
                'chart'   => 'bar',
                'columns' => [
                    ['name' => 'product', 'label' => 'SKU',       'type' => 'string'],
                    ['name' => 'qty',     'label' => 'Units',     'type' => 'integer'],
                    ['name' => 'value',   'label' => 'Value (₹)', 'type' => 'currency'],
                ],
                'rank_expr_map' => ['qty' => 'SUM(od.quantity)', 'value' => 'SUM(od.line_total)'],
                'sql' => "
                    SELECT od.product_id,
                           LEFT(od.product_name, 60) AS product,
                           SUM(od.quantity)          AS qty,
                           ROUND(SUM(od.line_total)) AS value
                    FROM v_order_details_enriched od
                    LEFT JOIN users u ON u.id = od.user_id
                    WHERE od.order_date BETWEEN :start_date AND :end_date
                      AND od.product_id IS NOT NULL
                      AND (:zone IS NULL OR u.zone = :zone)
                    GROUP BY od.product_id, product
                    ORDER BY {rank_expr} DESC
                    LIMIT :limit
                ",
            ],

            'top_mechanic_scanners' => [
                'chart'   => 'bar',
                'columns' => [
                    ['name' => 'mechanic_name',       'label' => 'Mechanic',      'type' => 'string'],
                    ['name' => 'scans',               'label' => 'Scans',         'type' => 'integer'],
                    ['name' => 'total_points',        'label' => 'Points earned', 'type' => 'integer'],
                    ['name' => 'unique_skus_scanned', 'label' => 'Unique SKUs',   'type' => 'integer'],
                ],
                'sql' => "
                    SELECT customer_id AS mechanic_id, mechanic_name,
                           COUNT(*) AS scans, SUM(points_earned) AS total_points,
                           COUNT(DISTINCT product_id) AS unique_skus_scanned
                    FROM v_scans_enriched
                    WHERE scan_date BETWEEN :start_date AND :end_date
                      AND customer_type = 'Mechanic'
                    GROUP BY customer_id, mechanic_name
                    ORDER BY scans DESC
                    LIMIT :limit
                ",
            ],

            'churn_candidates' => [
                'chart'   => 'table',
                'columns' => [
                    ['name' => 'shop_name',       'label' => 'Partner',     'type' => 'string'],
                    ['name' => 'customer_type',   'label' => 'Type',        'type' => 'string'],
                    ['name' => 'mobile_number',   'label' => 'Mobile',      'type' => 'string'],
                    ['name' => 'order_count',     'label' => 'Past orders', 'type' => 'integer'],
                    ['name' => 'last_order_date', 'label' => 'Last order',  'type' => 'date'],
                    ['name' => 'days_silent',     'label' => 'Days silent', 'type' => 'integer'],
                ],
                'sql' => "
                    SELECT sc.id AS customer_id, sc.shop_name, sc.type AS customer_type,
                           sc.mobile_number, prior.order_count,
                           DATE(prior.last_order_at) AS last_order_date,
                           DATEDIFF(NOW(), prior.last_order_at) AS days_silent
                    FROM secondary_customers sc
                    JOIN (SELECT buyer_id, COUNT(*) AS order_count,
                                 MAX(order_date) AS last_order_at
                          FROM orders WHERE buyer_id IS NOT NULL
                          GROUP BY buyer_id
                          HAVING COUNT(*) >= :min_prior_orders
                             AND MAX(order_date) < DATE_SUB(NOW(), INTERVAL :inactive_days DAY)
                    ) prior ON prior.buyer_id = sc.id
                    ORDER BY days_silent DESC
                    LIMIT :limit
                ",
            ],

            'low_productivity_beats' => [
                'chart'   => 'table',
                'columns' => [
                    ['name' => 'beat_name',      'label' => 'Beat',            'type' => 'string'],
                    ['name' => 'state_name',     'label' => 'State',           'type' => 'string'],
                    ['name' => 'outlets_mapped', 'label' => 'Outlets mapped',  'type' => 'integer'],
                    ['name' => 'visits',         'label' => 'Visits',          'type' => 'integer'],
                    ['name' => 'orders',         'label' => 'Orders',          'type' => 'integer'],
                    ['name' => 'order_value',    'label' => 'Order value (₹)', 'type' => 'currency'],
                ],
                'sql' => "
                    SELECT b.id AS beat_id, b.beat_name, s.state_name,
                           IFNULL(v.visit_count, 0) AS visits,
                           IFNULL(o.order_count, 0) AS orders,
                           ROUND(IFNULL(o.order_value, 0)) AS order_value,
                           COUNT(DISTINCT bc.customer_id) AS outlets_mapped
                    FROM beats b
                    LEFT JOIN states s ON s.id = b.state_id
                    LEFT JOIN (SELECT beat_id, COUNT(*) AS visit_count FROM v_visits_enriched
                               WHERE visit_date BETWEEN :start_date AND :end_date
                               GROUP BY beat_id) v ON v.beat_id = b.id
                    LEFT JOIN (SELECT buyer.beat_id AS beat_id, COUNT(*) AS order_count,
                                      SUM(o.grand_total) AS order_value
                               FROM orders o
                               LEFT JOIN secondary_customers buyer ON buyer.id = o.buyer_id
                               WHERE o.order_date BETWEEN :start_date AND :end_date
                                 AND buyer.beat_id IS NOT NULL
                               GROUP BY buyer.beat_id) o ON o.beat_id = b.id
                    LEFT JOIN beat_customers bc ON bc.beat_id = b.id
                    GROUP BY b.id, b.beat_name, s.state_name, v.visit_count, o.order_count, o.order_value
                    HAVING outlets_mapped > 0
                    ORDER BY (visits + orders) ASC
                    LIMIT :limit
                ",
            ],

            'new_outlets_added' => [
                'chart'   => 'bar',
                'columns' => [
                    ['name' => 'added_by',    'label' => 'Added by',    'type' => 'string'],
                    ['name' => 'zone',        'label' => 'Zone',        'type' => 'string'],
                    ['name' => 'new_outlets', 'label' => 'New outlets', 'type' => 'integer'],
                ],
                'sql' => "
                    SELECT IFNULL(u.name, '(unassigned)') AS added_by,
                           IFNULL(u.zone, '—')            AS zone,
                           COUNT(*)                       AS new_outlets
                    FROM secondary_customers sc
                    LEFT JOIN users u ON u.id = sc.created_by
                    WHERE DATE(sc.created_at) BETWEEN :start_date AND :end_date
                      AND sc.type IN ('Retailer', 'Dealer')
                    GROUP BY added_by, zone
                    ORDER BY new_outlets DESC
                    LIMIT :limit
                ",
            ],

            'inactive_outlets' => [
                'chart'   => 'table',
                'columns' => [
                    ['name' => 'shop_name',        'label' => 'Outlet',        'type' => 'string'],
                    ['name' => 'customer_type',    'label' => 'Type',          'type' => 'string'],
                    ['name' => 'beat_name',        'label' => 'Beat',          'type' => 'string'],
                    ['name' => 'assigned_rep',     'label' => 'Assigned rep',  'type' => 'string'],
                    ['name' => 'last_visit_date',  'label' => 'Last visit',    'type' => 'date'],
                    ['name' => 'days_since_visit', 'label' => 'Days quiet',    'type' => 'integer'],
                ],
                'sql' => "
                    SELECT sc.id AS customer_id, sc.shop_name, sc.type AS customer_type,
                           b.beat_name,
                           IFNULL(u.name, '—') AS assigned_rep, u.zone AS user_zone,
                           COALESCE(DATE(last_vr.last_visit_at), '—') AS last_visit_date,
                           DATEDIFF(NOW(), last_vr.last_visit_at) AS days_since_visit
                    FROM beat_customers bc
                    JOIN secondary_customers sc ON sc.id = bc.customer_id
                    LEFT JOIN beats b ON b.id = bc.beat_id
                    LEFT JOIN beat_users bu ON bu.beat_id = bc.beat_id
                    LEFT JOIN users u ON u.id = bu.user_id
                    LEFT JOIN (SELECT customer_id, MAX(created_at) AS last_visit_at
                               FROM visit_reports WHERE customer_id IS NOT NULL
                               GROUP BY customer_id) last_vr ON last_vr.customer_id = sc.id
                    WHERE (last_vr.last_visit_at IS NULL
                           OR last_vr.last_visit_at < DATE_SUB(NOW(), INTERVAL :inactive_days DAY))
                      AND (:zone IS NULL OR u.zone = :zone)
                    ORDER BY days_since_visit DESC
                    LIMIT :limit
                ",
            ],
        ];
    }

    public static function get(string $id): ?array
    {
        return self::registry()[$id] ?? null;
    }
}
