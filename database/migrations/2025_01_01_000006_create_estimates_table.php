<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('estimates', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('customer_id');
            $table->string('place_of_supply')->nullable();
            $table->string('estimate_no')->unique();
            $table->string('order_no')->nullable();
            $table->date('estimate_date');
            $table->string('payment_term')->nullable();
            $table->date('due_date')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->decimal('sub_total', 15, 2)->default(0);
            $table->enum('discount_type', ['amount', 'percentage'])->nullable();
            $table->decimal('discount', 15, 2)->default(0);
            $table->decimal('discount_amount', 15, 2)->default(0);
            $table->integer('tds')->default(0)->nullable();
            $table->decimal('tds_amount', 15, 2)->default(0);
            $table->decimal('adjustment', 15, 2)->default(0);
            $table->decimal('grand_total', 15, 2)->default(0);
            $table->text('customer_notes')->nullable();
            $table->text('t_c')->nullable();
            $table->integer('invoice_id')->nullable();
            $table->tinyInteger('status')->default(0);
            $table->timestamps();
            $table->index('customer_id');
            $table->index('user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('estimates');
    }
};
