<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('custom_pdf_values', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('estimate_id')->index();
            $table->unsignedBigInteger('label_id')->index();
            $table->text('value')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('custom_pdf_values');
    }
};
