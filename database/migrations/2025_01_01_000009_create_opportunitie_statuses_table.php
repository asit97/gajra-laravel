<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('opportunitie_statuses', function (Blueprint $table) {
            $table->increments('id');
            $table->string('status_name')->nullable();
            $table->integer('ordering')->default(1);
            $table->integer('created_by')->nullable();
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('opportunitie_statuses');
    }
};
