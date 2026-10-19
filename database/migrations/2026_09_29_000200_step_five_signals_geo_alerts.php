<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Location from GeoLite2 at ingest. Adding columns rewrites no existing event row.
        foreach (['events', 'sessions'] as $table) {
            Schema::table($table, function (Blueprint $t): void {
                $t->string('geo_country', 2)->nullable();
                $t->string('geo_region', 8)->nullable();
                $t->string('geo_city', 120)->nullable();
                $t->decimal('geo_lat', 8, 4)->nullable();
                $t->decimal('geo_lon', 8, 4)->nullable();
                $t->unsignedInteger('asn')->nullable();
                $t->string('asn_org', 160)->nullable();
            });
        }

        // Web Services people are exempt from the platform_change signal.
        Schema::table('identities', function (Blueprint $t): void {
            $t->boolean('is_web_services')->default(false);
        });

        Schema::create('signals', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('identity_id')->nullable()->constrained()->cascadeOnDelete();
            $t->foreignId('install_id')->nullable()->constrained()->cascadeOnDelete();
            $t->string('kind', 32);
            $t->unsignedSmallInteger('weight');
            // Same fingerprint means the same finding seen again: last_seen_at moves, nothing new is raised.
            $t->string('fingerprint', 128);
            $t->text('evidence');
            $t->jsonb('context')->nullable();
            $t->timestamp('first_seen_at', 6);
            $t->timestamp('last_seen_at', 6);
            $t->foreignId('acknowledged_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('acknowledged_at', 6)->nullable();
            $t->text('acknowledged_note')->nullable();
            $t->timestamp('snoozed_until', 6)->nullable();
            $t->timestamps();
            $t->unique(['kind', 'fingerprint']);
            $t->index(['identity_id', 'last_seen_at']);
            $t->index(['acknowledged_at', 'last_seen_at']);
        });

        // One row per alert sent, so each finding is sent once.
        Schema::create('alert_notifications', function (Blueprint $t): void {
            $t->id();
            $t->string('dedupe_key', 191)->unique();
            $t->string('kind', 32);
            $t->foreignId('signal_id')->nullable()->constrained()->nullOnDelete();
            $t->string('subject', 255);
            $t->jsonb('channels');
            $t->timestamp('sent_at', 6);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('alert_notifications');
        Schema::dropIfExists('signals');
        Schema::table('identities', fn (Blueprint $t) => $t->dropColumn('is_web_services'));
        foreach (['events', 'sessions'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->dropColumn(['geo_country', 'geo_region', 'geo_city', 'geo_lat', 'geo_lon', 'asn', 'asn_org']));
        }
    }
};
