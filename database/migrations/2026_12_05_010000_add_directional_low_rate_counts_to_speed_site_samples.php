<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Directional basic-rate counts, added so triage can score the download
 * direction (AP -> client) on its own. The combined low-rate count also fires
 * when only the client's uplink is slow, which is common and much less
 * informative about the user's experience.
 *
 * Nullable on purpose: historical rows have no directional split, and null
 * means "not recorded" rather than zero.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('speed_site_samples', function (Blueprint $table): void {
            $table->unsignedInteger('ap_low_wireless_count')->nullable()->after('low_rate_wireless_count');
            $table->unsignedInteger('client_low_wireless_count')->nullable()->after('ap_low_wireless_count');
        });
    }

    public function down(): void
    {
        Schema::table('speed_site_samples', function (Blueprint $table): void {
            $table->dropColumn(['ap_low_wireless_count', 'client_low_wireless_count']);
        });
    }
};
