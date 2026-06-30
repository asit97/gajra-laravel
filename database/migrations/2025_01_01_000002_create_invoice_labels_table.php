<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('invoice_labels', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('invoice_setting_id');
            $table->string('name');
            $table->string('page_heading')->nullable();
            $table->string('icon')->nullable();
            $table->tinyInteger('page');
            $table->timestamps();
            $table->foreign('invoice_setting_id')->references('id')->on('invoice_settings')->onDelete('cascade');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invoice_labels');
    }
};
