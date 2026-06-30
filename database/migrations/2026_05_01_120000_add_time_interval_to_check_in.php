<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `check_in` is missing `time_interval` (string like "00:35:42" — duration
 * spent at the dealer, computed at checkout). Multiple controllers and the
 * CheckIn model fillable expect it, so checkout fails with:
 *   Unknown column 'time_interval' in 'SET'
 *
 * Adding it as nullable string(20) — covers any HH:MM:SS format from
 * gmdate() and leaves room for variations.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('check_in', function (Blueprint $table) {
            if (! Schema::hasColumn('check_in', 'time_interval')) {
                $table->string('time_interval', 20)->nullable()->after('checkout_time');
            }
        });
    }

    public function down(): void
    {
        Schema::table('check_in', function (Blueprint $table) {
            if (Schema::hasColumn('check_in', 'time_interval')) {
                $table->dropColumn('time_interval');
            }
        });
    }
};
