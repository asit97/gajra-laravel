<?php

/**
 * Brings Gajra-Pilot's loyalty schema in line with what the Silver-Sarthi
 * React Native app expects.
 *
 * Why this exists:
 *   The customer-facing controllers in this Laravel codebase (CustomerController,
 *   DashboardController, TransactionHistoryController, GiftController, etc.) were
 *   originally built against the Silver-Sarthi schema, which has ~22 extra columns
 *   across 5 tables. When we cloned ksb-pr -> Gajra-Pilot on 2026-04-21 the DB
 *   import was a Gajra dump that didn't include those columns. First call to
 *   /api/customerLogin from the mobile app crashed on a missing fcm_token column.
 *
 * What this does:
 *   Adds the exact columns (types/nullability/defaults copied verbatim from
 *   fkdev_local) so the customer-side endpoints stop hitting "Unknown column" errors.
 *
 * Tables touched and rough screen mapping:
 *   - customers              -> login OTP, profile, signup
 *   - customer_details       -> KYC, bank details, push notifications
 *   - addresses              -> polymorphic shop/billing address support
 *   - gifts                  -> customer-type-filtered catalogue
 *   - states                 -> GST jurisdiction lookup
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // ──────────────────────────────────────────────────────────────
        // customers — login/OTP + retailer profile fields
        // ──────────────────────────────────────────────────────────────
        Schema::table('customers', function (Blueprint $table) {
            // Holds the 4-6 digit OTP between customerLogin and verifyotp.
            // Original schema uses int(11), nullable.
            $table->integer('otp')->nullable();

            // Secondary phone number on the profile screen.
            $table->string('contact_number', 191)->nullable();

            // String, not date — original dump stored as varchar.
            $table->string('creation_date', 255)->nullable();

            // JSON blob for custom per-tenant fields (longtext in source).
            $table->longText('custom_fields')->nullable();

            // For sub-retailers / parent-child retailer hierarchy.
            $table->bigInteger('parent_id')->nullable();

            // 1 = shipping address same as billing (default in source).
            $table->tinyInteger('same_address')->default(1);

            // ERP/SAP customer code.
            $table->string('sap_code', 225)->nullable();

            // Shop photo URL, displayed in ProfileScreen.
            $table->string('shop_image', 350)->nullable();

            // Activity state ("active", "blocked" etc.) — free-form string in source.
            $table->string('working_status', 255)->nullable();
        });

        // ──────────────────────────────────────────────────────────────
        // customer_details — KYC, bank details, FCM token
        // ──────────────────────────────────────────────────────────────
        Schema::table('customer_details', function (Blueprint $table) {
            // Push notification token from React Native's Firebase Messaging.
            // Set on every customerLogin/verifyotp — THIS WAS THE BLOCKER.
            $table->text('fcm_token')->nullable();

            // Bank passbook details — captured in KYC screen, used for NEFT redemption.
            $table->string('account_holder', 125)->nullable();
            $table->string('account_number', 125)->nullable();
            $table->string('bank_name', 125)->nullable();
            $table->string('ifsc_code', 125)->nullable();

            // KYC document verification states. 0 = pending, 1 = approved, etc.
            // All tinyint, NOT NULL, default 0 in the source schema.
            $table->tinyInteger('bank_status')->default(0);
            $table->tinyInteger('aadhar_no_status')->default(0);
            $table->tinyInteger('pan_no_status')->default(0);
            $table->tinyInteger('gstin_no_status')->default(0);
            $table->tinyInteger('otherid_no_status')->default(0);

            // FK-ish reference to the admin user who last changed a KYC status.
            $table->bigInteger('status_update_by')->nullable();
        });

        // ──────────────────────────────────────────────────────────────
        // addresses — polymorphic morph columns
        // ──────────────────────────────────────────────────────────────
        // The Address model in ksb-pr is polymorphic — one address row can
        // belong to a customer, retailer, or shop. Both columns are varchar in source.
        Schema::table('addresses', function (Blueprint $table) {
            $table->string('model_type', 255)->nullable();
            $table->string('model_id', 255)->nullable();
        });

        // ──────────────────────────────────────────────────────────────
        // gifts — catalogue filter
        // ──────────────────────────────────────────────────────────────
        // Lets the catalogue show different gifts to different customer types
        // (e.g. retailer vs mechanic). Optional FK to customer_types.id.
        Schema::table('gifts', function (Blueprint $table) {
            $table->bigInteger('customer_type_id')->nullable();
        });

        // ──────────────────────────────────────────────────────────────
        // states — GST jurisdiction code
        // ──────────────────────────────────────────────────────────────
        // Two-digit GST state code (e.g. "27" for Maharashtra). Used for
        // GSTIN validation on the KYC screen.
        Schema::table('states', function (Blueprint $table) {
            $table->string('gst_code', 255)->nullable();
        });
    }

    public function down(): void
    {
        // Reversal in opposite order so any future FKs unwind cleanly.
        Schema::table('states', function (Blueprint $table) {
            $table->dropColumn('gst_code');
        });

        Schema::table('gifts', function (Blueprint $table) {
            $table->dropColumn('customer_type_id');
        });

        Schema::table('addresses', function (Blueprint $table) {
            $table->dropColumn(['model_type', 'model_id']);
        });

        Schema::table('customer_details', function (Blueprint $table) {
            $table->dropColumn([
                'fcm_token',
                'account_holder', 'account_number', 'bank_name', 'ifsc_code',
                'bank_status', 'aadhar_no_status', 'pan_no_status',
                'gstin_no_status', 'otherid_no_status', 'status_update_by',
            ]);
        });

        Schema::table('customers', function (Blueprint $table) {
            $table->dropColumn([
                'otp', 'contact_number', 'creation_date', 'custom_fields',
                'parent_id', 'same_address', 'sap_code', 'shop_image', 'working_status',
            ]);
        });
    }
};
