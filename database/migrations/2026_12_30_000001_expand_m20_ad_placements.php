<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Add the three client-approved M20 locations without changing existing campaigns,
 * media, subscription records or previously approved Orbit UI.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('ad_sponsors', function (Blueprint $table): void {
            $table->string('venue_address', 250)->nullable();
            $table->decimal('venue_latitude', 10, 7)->nullable();
            $table->decimal('venue_longitude', 10, 7)->nullable();
            $table->string('venue_hours', 180)->nullable();
        });
        Schema::create('ad_viewer_suppressions', function (Blueprint $table): void {
            $table->id();
            $table->char('viewer_digest', 64);
            $table->uuid('campaign_id');
            $table->string('action', 16);
            $table->timestamp('until_at');
            $table->timestamp('created_at');
            $table->unique(['viewer_digest', 'campaign_id'], 'ad_viewer_suppression_unique');
            $table->index(['until_at'], 'ad_viewer_suppression_expiry');
            $table->foreign('campaign_id')->references('id')->on('ad_campaigns')->cascadeOnDelete();
        });
        DB::table('ad_placements')->insertOrIgnore([
            ['key'=>'map.pin','enabled'=>false,'component_name'=>'OrbitSponsoredMapPin',
                'disclosure_mode'=>'Sponsored','rule_version'=>1],
            ['key'=>'person.panel','enabled'=>false,'component_name'=>'OrbitSponsoredPersonCard',
                'disclosure_mode'=>'Sponsored','rule_version'=>1],
            ['key'=>'stories.interstitial','enabled'=>false,'component_name'=>'OrbitSponsoredStory',
                'disclosure_mode'=>'Sponsored','rule_version'=>1],
        ]);
    }

    public function down(): void
    {
        // Never drop campaigns, subscriptions, existing placements or private data.
        Schema::dropIfExists('ad_viewer_suppressions');
        Schema::table('ad_sponsors', function (Blueprint $table): void {
            $table->dropColumn(['venue_address','venue_latitude','venue_longitude','venue_hours']);
        });
    }
};
