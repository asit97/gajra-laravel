<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lead_check_in', function (Blueprint $table) {
            $table->id();
            $table->string('active', 1)->default('Y');
            $table->unsignedBigInteger('lead_id')->nullable()->index();
            $table->unsignedBigInteger('user_id')->nullable()->index();
            $table->date('checkin_date');
            $table->time('checkin_time');
            $table->string('checkin_latitude', 250)->nullable();
            $table->string('checkin_longitude', 250)->nullable();
            $table->string('checkin_address', 250)->nullable();
            $table->date('checkout_date')->nullable();
            $table->time('checkout_time')->nullable();
            $table->time('time_interval')->nullable();
            $table->string('checkout_latitude', 250)->nullable();
            $table->string('checkout_longitude', 250)->nullable();
            $table->string('checkout_address', 250)->nullable();
            $table->string('checkout_note')->nullable();
            $table->string('distance', 250)->nullable();
            $table->softDeletes();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lead_check_in');
    }
};
