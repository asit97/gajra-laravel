<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * AI Query Views — V2 (broader surface for the free-form chat).
 *
 * The original migration (2026_04_22_000000_create_ai_query_views.php) created
 * 4 fact views: v_orders_enriched, v_visits_enriched, v_scans_enriched,
 * v_order_details_enriched. Those power the 10 hard-coded NL templates.
 *
 * This migration ADDS 4 more views so the NEW free-form chat path can answer
 * "anything" about Gajra's data — partners, products, territories, and loyalty
 * redemptions — not just orders/visits/scans.
 *
 * SAME safety contract as V1:
 *   - These views are the ONLY tables the free-form SQL path may read from.
 *     The SafeSqlValidator (Laravel) rejects any query that references a table
 *     NOT on this whitelist, so Claude-generated SQL can never reach a raw
 *     table or a hidden column.
 *   - Every view DELIBERATELY OMITS sensitive columns:
 *       secondary_customers → no pan_number, aadhar, bank_account_number,
 *                             ifsc_code, account_holder_name, *_photo, gps
 *       redemptions         → no account_number, ifsc_code, account_holder,
 *                             invoice_number, bank_name
 *       users               → no password, email, remember_token, mobile,
 *                             notification_id (only name/zone/designation kept)
 *
 * The read-only DB user (fkdev_ro) already has SELECT on gajra_local.*, so new
 * views are readable immediately — no GRANT needed.
 *
 * Re-runnable: every view is DROP-then-CREATE, so running this migration twice
 * is harmless.
 */
return new class extends Migration
{
    public function up(): void
    {
        // -------------------------------------------------------------------
        // v_customers_enriched — one row per partner (types MECHANIC / RETAILER
        // / WORKSHOP / GARAGE). Geo is resolved by JOINING the state/district/
        // city lookup tables: the denormalised text columns (sc.state etc.) are
        // 100% empty in this dataset, but state_id/city_id are 100% populated.
        // Lifetime stats are intentionally NOT baked in here — the chat can
        // JOIN this view to v_orders_enriched / v_scans_enriched when it needs
        // "top partners by sales" etc. A clean dimension view stays fast.
        // -------------------------------------------------------------------
        DB::statement("DROP VIEW IF EXISTS v_customers_enriched");
        DB::statement("
            CREATE VIEW v_customers_enriched AS
            SELECT
                sc.id                       AS customer_id,
                sc.shop_name,
                sc.owner_name,
                sc.type                     AS customer_type,   -- MECHANIC / RETAILER / WORKSHOP / GARAGE
                sc.sub_type,
                sc.mobile_number,
                sc.vehicle_segment,
                sc.belt_area_market_name    AS market_area,
                st.state_name,
                dt.district_name,
                ct.city_name,
                sc.beat_id,
                sc.opportunity_status,
                sc.status,
                sc.active,
                DATE(sc.created_at)         AS created_date,
                sc.created_by               AS added_by_user_id,
                u.name                      AS added_by_name,
                u.zone                      AS added_by_zone
            FROM secondary_customers sc
            LEFT JOIN users u      ON u.id  = sc.created_by
            LEFT JOIN states st    ON st.id = sc.state_id
            LEFT JOIN districts dt ON dt.id = sc.district_id
            LEFT JOIN cities ct    ON ct.id = sc.city_id
        ");

        // -------------------------------------------------------------------
        // v_products_enriched — one row per SKU, with brand / category /
        // subcategory / unit NAMES resolved (chat shouldn't have to know IDs).
        // -------------------------------------------------------------------
        DB::statement("DROP VIEW IF EXISTS v_products_enriched");
        DB::statement("
            CREATE VIEW v_products_enriched AS
            SELECT
                p.id                AS product_id,
                p.product_name,
                p.display_name,
                p.part_no,
                p.model_no,
                p.product_no,
                p.brand_id,
                b.brand_name,
                p.category_id,
                c.category_name,
                p.subcategory_id,
                sub.subcategory_name,
                p.unit_id,
                um.unit_name,
                p.active,
                p.ranking,
                DATE(p.created_at)  AS created_date
            FROM products p
            LEFT JOIN brands b          ON b.id   = p.brand_id
            LEFT JOIN categories c      ON c.id   = p.category_id
            LEFT JOIN subcategories sub ON sub.id = p.subcategory_id
            LEFT JOIN unit_measures um  ON um.id  = p.unit_id
        ");

        // -------------------------------------------------------------------
        // v_beats_enriched — one row per beat/territory, with geo NAMES.
        // (beats stores only *_id geo, so we join states/districts/cities.)
        // Outlet counts are NOT baked in — chat can JOIN v_customers_enriched
        // on beat_id when needed.
        // -------------------------------------------------------------------
        DB::statement("DROP VIEW IF EXISTS v_beats_enriched");
        DB::statement("
            CREATE VIEW v_beats_enriched AS
            SELECT
                b.id                AS beat_id,
                b.beat_name,
                b.active,
                b.region_id,
                b.state_id,
                s.state_name,
                b.district_id,
                d.district_name,
                b.city_id,
                ci.city_name,
                DATE(b.created_at)  AS created_date
            FROM beats b
            LEFT JOIN states s    ON s.id  = b.state_id
            LEFT JOIN districts d ON d.id  = b.district_id
            LEFT JOIN cities ci   ON ci.id = b.city_id
        ");

        // -------------------------------------------------------------------
        // v_redemptions_enriched — one row per loyalty redemption (mechanics
        // cashing in points). Bank/UPI detail columns are OMITTED. Joined to
        // the partner for name + geo.
        // -------------------------------------------------------------------
        DB::statement("DROP VIEW IF EXISTS v_redemptions_enriched");
        DB::statement("
            CREATE VIEW v_redemptions_enriched AS
            SELECT
                r.id                  AS redemption_id,
                r.customer_id,
                sc.shop_name          AS customer_name,
                sc.owner_name,
                sc.type               AS customer_type,
                st.state_name,
                ct.city_name,
                r.redeem_mode,
                r.redeem_amount,
                r.status,
                r.gift_id,
                DATE(r.created_at)    AS redeem_date,
                DATE(r.approve_date)  AS approve_date,
                r.created_by
            FROM redemptions r
            LEFT JOIN secondary_customers sc ON sc.id = r.customer_id
            LEFT JOIN states st ON st.id = sc.state_id
            LEFT JOIN cities ct ON ct.id = sc.city_id
        ");
    }

    public function down(): void
    {
        DB::statement("DROP VIEW IF EXISTS v_customers_enriched");
        DB::statement("DROP VIEW IF EXISTS v_products_enriched");
        DB::statement("DROP VIEW IF EXISTS v_beats_enriched");
        DB::statement("DROP VIEW IF EXISTS v_redemptions_enriched");
    }
};
