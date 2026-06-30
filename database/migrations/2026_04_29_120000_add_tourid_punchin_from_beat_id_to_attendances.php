<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Adds three columns to `attendances` that the AttendanceController already
 * tries to write but Gajra's schema is missing (cloned from KSB which had
 * them). Without these the punch-in flow throws SQLSTATE[42S22] "Unknown
 * column 'tourid'".
 *
 * - tourid       → links the punch-in to a tour_programmes entry
 * - punchin_from → "App" / "Web" / etc.
 * - beat_id      → the assigned beat for the day, set after insert
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attendances', function (Blueprint $table) {
            if (! Schema::hasColumn('attendances', 'tourid')) {
                $table->unsignedBigInteger('tourid')->nullable()->after('punchin_image');
            }
            if (! Schema::hasColumn('attendances', 'punchin_from')) {
                $table->string('punchin_from', 32)->nullable()->after('working_type');
            }
            if (! Schema::hasColumn('attendances', 'beat_id')) {
                $table->unsignedBigInteger('beat_id')->nullable()->after('punchin_from');
            }
        });
    }

    public function down(): void
    {
        Schema::table('attendances', function (Blueprint $table) {
            if (Schema::hasColumn('attendances', 'tourid')) {
                $table->dropColumn('tourid');
            }
            if (Schema::hasColumn('attendances', 'punchin_from')) {
                $table->dropColumn('punchin_from');
            }
            if (Schema::hasColumn('attendances', 'beat_id')) {
                $table->dropColumn('beat_id');
            }
        });
    }
};
