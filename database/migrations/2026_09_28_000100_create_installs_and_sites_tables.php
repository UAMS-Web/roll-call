<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('installs', function (Blueprint $table): void {
            $table->id();
            $table->char('public_id', 26)->unique();
            $table->string('name');
            $table->string('url');
            $table->string('environment', 16)->default('production');
            // Full install key, encrypted at rest. The hub needs the plain key to recompute HMACs.
            $table->text('key');
            $table->timestamp('key_rotated_at')->nullable();
            $table->timestamp('disabled_at')->nullable();
            $table->boolean('is_demo')->default(false);
            $table->string('agent_version', 32)->nullable();
            $table->string('wp_version', 32)->nullable();
            $table->string('php_version', 32)->nullable();
            $table->boolean('is_multisite')->default(false);
            $table->timestamp('last_ping_at', 6)->nullable();
            $table->unsignedInteger('queue_depth')->default(0);
            $table->timestamp('oldest_queued_at', 6)->nullable();
            $table->timestamp('last_ship_at', 6)->nullable();
            $table->decimal('clock_skew_seconds', 10, 3)->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();
        });

        Schema::create('sites', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('install_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('blog_id');
            $table->string('name')->nullable();
            $table->string('url')->nullable();
            $table->timestamps();
            $table->unique(['install_id', 'blog_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sites');
        Schema::dropIfExists('installs');
    }
};
