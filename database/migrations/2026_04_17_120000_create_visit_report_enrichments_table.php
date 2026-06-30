<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Stores the AI-enriched output for each visit report.
     * One row per visit_report_id. Fully additive — no changes to visit_reports.
     *
     * @return void
     */
    public function up()
    {
        Schema::create('visit_report_enrichments', function (Blueprint $table) {
            $table->id();

            // Link back to the source row. Unique = one enrichment per report.
            $table->unsignedBigInteger('visit_report_id')->unique();

            // Lifecycle: pending (queued) -> processing -> done | failed
            $table->string('status', 20)->default('pending')->index();

            // Structured fields extracted by the Python service.
            // Kept as JSON because the shape may evolve while we learn.
            $table->json('competitors')->nullable();   // e.g. ["Sabar Pumps", "Havells"]
            $table->json('products')->nullable();      // e.g. ["5HP submersible"]
            $table->json('signals')->nullable();       // e.g. ["ORDER_PLACED", "PRICE_OBJECTION"]

            // Scalars we'll want to query/filter on directly.
            $table->tinyInteger('quality_score')->nullable()->index();   // 0–10
            $table->string('sentiment', 20)->nullable()->index();        // positive|neutral|negative
            $table->string('language', 20)->nullable();                  // en|hi-en|hi|...
            $table->date('next_action_date')->nullable()->index();

            // Full response from the AI service — keep for debugging & future re-parsing.
            $table->json('raw_response')->nullable();

            // Observability.
            $table->string('model', 80)->nullable();         // e.g. claude-sonnet-4-6
            $table->unsignedInteger('latency_ms')->nullable();
            $table->text('error')->nullable();               // populated when status=failed

            $table->timestamps();

            $table->foreign('visit_report_id')
                  ->references('id')
                  ->on('visit_reports')
                  ->onDelete('cascade');
        });
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('visit_report_enrichments');
    }
};
