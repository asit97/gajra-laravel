<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shipping_addresses', function (Blueprint $table) {
            $table->unsignedBigInteger('id')->primary();
            $table->string('active', 1)->default('Y');
            $table->string('address1', 250)->default('');
            $table->string('address2', 250)->default('');
            $table->string('landmark', 250)->default('');
            $table->string('locality', 250)->default('');
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('country_id')->nullable();
            $table->unsignedBigInteger('state_id')->nullable();
            $table->unsignedBigInteger('district_id')->nullable();
            $table->unsignedBigInteger('city_id')->nullable();
            $table->unsignedBigInteger('pincode_id')->nullable();
            $table->string('zipcode', 250)->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->string('model_type')->nullable();
            $table->string('model_id')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shipping_addresses');
    }
};
