<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Adds `city_id` to `attendances` so the rep's selected city at punch-in is
 * always persisted — even when no tour plan exists. Previously the city
 * dropdown selection was only written to `tour_details.visited_cityid` and
 * required a `tourid` to be set, meaning ad-hoc punch-ins lost the city.
 *
 * The Today's Focus resolver uses this as a fallback when there's no tour
 * linkage on the attendance row.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attendances', function (Blueprint $table) {
            if (! Schema::hasColumn('attendances', 'city_id')) {
                $table->unsignedBigInteger('city_id')->nullable()->after('beat_id');
            }
        });
    }

    public function down(): void
    {
        Schema::table('attendances', function (Blueprint $table) {
            if (Schema::hasColumn('attendances', 'city_id')) {
                $table->dropColumn('city_id');
            }
        });
    }
};
