<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // WordPress login sessions, derived from census snapshots.
        Schema::create('sessions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('install_id')->constrained()->restrictOnDelete();
            $table->foreignId('account_id')->nullable()->constrained()->nullOnDelete();
            $table->char('token_hash', 64);
            $table->string('user_login', 60)->nullable();
            $table->string('ip', 45)->nullable();
            $table->char('ip_hash', 64)->nullable();
            $table->string('ip_class', 16)->default('unknown');
            $table->string('user_agent', 512)->nullable();
            $table->string('ua_family', 32)->nullable();
            $table->string('ua_os', 32)->nullable();
            $table->timestamp('login_at', 6)->nullable();
            $table->timestamp('expires_at', 6)->nullable();
            $table->timestamp('first_seen_at', 6);
            $table->timestamp('last_seen_at', 6)->nullable();
            $table->timestamp('last_census_at', 6);
            $table->timestamp('ended_at', 6)->nullable();
            $table->string('end_reason', 16)->nullable();
            $table->unsignedBigInteger('login_event_id')->nullable();
            $table->timestamps();

            $table->unique(['install_id', 'token_hash']);
            $table->index(['ended_at', 'last_seen_at']);
            $table->index(['account_id', 'ended_at']);
        });

        // Census-time counts, one row per install per census, for the Active now sparkline.
        Schema::create('activity_samples', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('install_id')->constrained()->restrictOnDelete();
            $table->timestamp('sampled_at', 6);
            $table->unsignedInteger('open_sessions');
            $table->unsignedInteger('active_5m');
            $table->index(['sampled_at', 'install_id']);
        });

        Schema::create('health_pings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('install_id')->constrained()->restrictOnDelete();
            $table->char('batch_id', 26)->nullable();
            $table->timestamp('received_at', 6);
            $table->string('agent_version', 32)->nullable();
            $table->unsignedInteger('queue_depth')->default(0);
            $table->decimal('clock_skew_seconds', 10, 3)->nullable();
            $table->text('last_error')->nullable();
            $table->index(['install_id', 'received_at']);
        });

        Schema::create('known_networks', function (Blueprint $table): void {
            $table->id();
            $table->string('cidr', 49);
            $table->string('label');
            $table->string('ip_class', 16);
            $table->text('notes')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('known_networks');
        Schema::dropIfExists('health_pings');
        Schema::dropIfExists('activity_samples');
        Schema::dropIfExists('sessions');
    }
};
