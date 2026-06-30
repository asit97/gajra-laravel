<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * AI Query Views.
 *
 * These views are the ONLY surface the AI-query feature reads from.
 * Every NL template (Tier A + Tier B) uses one of these + a simple WHERE/GROUP.
 *
 * Why views:
 *   1. Safety — the free-form fallback uses Claude-generated SQL. If we give
 *      Claude a whitelist of views (not raw tables), it can't reach columns
 *      we don't want exposed (passwords, bank details, PII, etc.).
 *   2. Simplicity — templates become one-liners, easy to read + maintain.
 *   3. Performance — consistent join paths let the query planner optimise.
 *
 * The views NEVER expose:
 *   - users.password, users.email
 *   - secondary_customers.pan_number, aadhar, bank_account_number, ifsc_code
 *   - any column whose leakage would matter
 */
return new class extends Migration
{
    public function up(): void
    {
        // v_orders_enriched — one row per order, with rep + buyer + seller + geo joined
        DB::statement("DROP VIEW IF EXISTS v_orders_enriched");
        DB::statement("
            CREATE VIEW v_orders_enriched AS
            SELECT
                o.id                            AS order_id,
                o.orderno,
                o.order_date,
                o.grand_total,
                o.total_qty,
                o.created_by                    AS user_id,
                u.name                          AS user_name,
                u.zone                          AS user_zone,
                u.designation_id                AS designation_id,
                o.buyer_id,
                buyer.shop_name                 AS buyer_name,
                buyer.type                      AS buyer_type,
                buyer.beat_id                   AS buyer_beat_id,
                buyer.state_id                  AS buyer_state_id,
                buyer.city_id                   AS buyer_city_id,
                o.seller_id,
                seller.shop_name                AS seller_name,
                seller.type                     AS seller_type
            FROM orders o
            LEFT JOIN users u                   ON u.id = o.created_by
            LEFT JOIN secondary_customers buyer ON buyer.id = o.buyer_id
            LEFT JOIN secondary_customers seller ON seller.id = o.seller_id
        ");

        // v_visits_enriched — one row per visit, rep + customer + beat joined
        DB::statement("DROP VIEW IF EXISTS v_visits_enriched");
        DB::statement("
            CREATE VIEW v_visits_enriched AS
            SELECT
                vr.id                           AS visit_id,
                DATE(vr.created_at)             AS visit_date,
                vr.created_at,
                vr.user_id,
                u.name                          AS user_name,
                vr.customer_id,
                sc.shop_name                    AS customer_name,
                sc.type                         AS customer_type,
                sc.state_id                     AS customer_state_id,
                sc.city_id                      AS customer_city_id,
                ci.beatscheduleid               AS beat_id,
                b.beat_name,
                vr.visit_type_id,
                vt.type_name                    AS visit_type,
                CHAR_LENGTH(IFNULL(vr.description, '')) AS description_length,
                vre.quality_score               AS ai_quality_score,
                vre.sentiment                   AS ai_sentiment
            FROM visit_reports vr
            LEFT JOIN users u                   ON u.id = vr.user_id
            LEFT JOIN secondary_customers sc    ON sc.id = vr.customer_id
            LEFT JOIN check_in ci               ON ci.id = vr.checkin_id
            LEFT JOIN beats b                   ON b.id = ci.beatscheduleid
            LEFT JOIN visit_types vt            ON vt.id = vr.visit_type_id
            LEFT JOIN visit_report_enrichments vre ON vre.visit_report_id = vr.id
                                                   AND vre.status = 'done'
        ");

        // v_scans_enriched — one row per coupon scan, mechanic + product + geo joined
        DB::statement("DROP VIEW IF EXISTS v_scans_enriched");
        DB::statement("
            CREATE VIEW v_scans_enriched AS
            SELECT
                th.id                           AS scan_id,
                DATE(th.created_at)             AS scan_date,
                th.created_at,
                th.customer_id,
                sc.shop_name                    AS mechanic_name,
                sc.type                         AS customer_type,
                sc.state_id                     AS mechanic_state_id,
                sc.city_id                      AS mechanic_city_id,
                th.coupon_code,
                th.point                        AS points_earned,
                c.product_id                    AS product_id,
                p.product_name,
                p.category_id,
                p.subcategory_id
            FROM transaction_histories th
            LEFT JOIN secondary_customers sc    ON sc.id = th.customer_id
            LEFT JOIN coupons c                 ON c.coupon = th.coupon_code
            LEFT JOIN products p                ON p.id = c.product_id
        ");

        // v_order_details_enriched — one row per ORDER LINE, with order + product
        DB::statement("DROP VIEW IF EXISTS v_order_details_enriched");
        DB::statement("
            CREATE VIEW v_order_details_enriched AS
            SELECT
                od.id                           AS line_id,
                od.order_id,
                od.product_id,
                p.product_name,
                p.category_id,
                p.subcategory_id,
                p.brand_id,
                od.quantity,
                od.price,
                od.line_total,
                o.order_date,
                o.created_by                    AS user_id,
                o.buyer_id,
                buyer.state_id                  AS buyer_state_id
            FROM order_details od
            LEFT JOIN products p                ON p.id = od.product_id
            LEFT JOIN orders o                  ON o.id = od.order_id
            LEFT JOIN secondary_customers buyer ON buyer.id = o.buyer_id
        ");
    }

    public function down(): void
    {
        DB::statement("DROP VIEW IF EXISTS v_orders_enriched");
        DB::statement("DROP VIEW IF EXISTS v_visits_enriched");
        DB::statement("DROP VIEW IF EXISTS v_scans_enriched");
        DB::statement("DROP VIEW IF EXISTS v_order_details_enriched");
    }
};
