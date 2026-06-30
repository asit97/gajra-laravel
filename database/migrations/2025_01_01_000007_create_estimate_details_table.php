<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('estimate_details', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('estimate_id');
            $table->unsignedBigInteger('product_id')->nullable();
            $table->string('product_dec')->nullable();
            $table->string('hsn_sac')->nullable();
            $table->string('hsn_sac_type')->nullable();
            $table->integer('quantity')->default(1);
            $table->decimal('mrp', 15, 2)->default(0);
            $table->integer('tax')->nullable();
            $table->decimal('tax_amount', 15, 2)->default(0);
            $table->decimal('amount', 15, 2)->default(0);
            $table->timestamps();
            $table->index('estimate_id');
            $table->index('product_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('estimate_details');
    }
};
