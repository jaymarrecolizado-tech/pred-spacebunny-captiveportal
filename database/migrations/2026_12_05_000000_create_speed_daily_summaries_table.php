<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per day of measured traffic.
 *
 * The raw site samples are pruned after 30 days, but these daily totals are
 * kept indefinitely, so history survives the cleanup and the trend chart
 * reads 14 rows instead of scanning hundreds of thousands of samples.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('speed_daily_summaries', function (Blueprint $table): void {
            $table->id();
            $table->date('sampled_on')->unique();
            $table->unsignedInteger('samples_count')->default(0);
            $table->unsignedInteger('sampled_sites')->default(0);
            $table->unsignedBigInteger('down_bytes')->default(0);
            $table->unsignedBigInteger('up_bytes')->default(0);
            $table->unsignedInteger('matched_clients')->default(0);
            $table->unsignedInteger('unmatched_clients')->default(0);
            $table->decimal('avg_down_mbps', 12, 3)->nullable();
            $table->decimal('avg_up_mbps', 12, 3)->nullable();
            $table->decimal('peak_down_mbps', 12, 3)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('speed_daily_summaries');
    }
};
