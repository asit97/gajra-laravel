<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ReportController::getAttendance and getAttendanceSummary both SELECT
 * `attendance_status` and `remark_status` from `attendances`. Gajra's clone
 * is missing both columns, which fails the DataTables query for the
 * Attendance Detail Report and Attendance Summary Report admin pages.
 *
 * Adding the columns matches the controller's expectations and unblocks
 * those pages (and the existing-but-disabled Delete Attendance button).
 *
 * - attendance_status: 0 = Pending, 1 = Approved, 2 = Rejected
 * - remark_status:    text remark from approver/rejector
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attendances', function (Blueprint $table) {
            if (! Schema::hasColumn('attendances', 'attendance_status')) {
                $table->tinyInteger('attendance_status')->nullable()->default(0)->after('flag');
            }
            if (! Schema::hasColumn('attendances', 'remark_status')) {
                $table->string('remark_status', 500)->nullable()->after('attendance_status');
            }
        });
    }

    public function down(): void
    {
        Schema::table('attendances', function (Blueprint $table) {
            if (Schema::hasColumn('attendances', 'attendance_status')) {
                $table->dropColumn('attendance_status');
            }
            if (Schema::hasColumn('attendances', 'remark_status')) {
                $table->dropColumn('remark_status');
            }
        });
    }
};
