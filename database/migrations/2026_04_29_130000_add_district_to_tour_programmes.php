<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * tour_programmes is missing `district` (and the codebase treats `town` as a
 * city_id rather than text, but Gajra inherited a string `town` column from
 * the KSB clone). Real CreatePlan submissions fail with:
 *   Unknown column 'district' in 'INSERT INTO'
 *
 * Adding the missing district column. We don't change `town`'s type — the
 * code paths handle both numeric IDs and city-name strings (read side falls
 * back to (string) $plan->town when the City lookup misses).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tour_programmes', function (Blueprint $table) {
            if (! Schema::hasColumn('tour_programmes', 'district')) {
                $table->unsignedBigInteger('district')->nullable()->after('town');
            }
        });
    }

    public function down(): void
    {
        Schema::table('tour_programmes', function (Blueprint $table) {
            if (Schema::hasColumn('tour_programmes', 'district')) {
                $table->dropColumn('district');
            }
        });
    }
};
