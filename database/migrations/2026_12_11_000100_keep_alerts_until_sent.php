<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('alert_notifications', function (Blueprint $t): void {
            // The channels an alert has yet to reach, what to send them, and how often that was tried.
            $t->jsonb('pending')->default('[]');
            $t->text('body')->nullable();
            $t->unsignedInteger('attempts')->default(0);
        });

        // When a scheduled job last finished, as of the moment that run began.
        Schema::create('heartbeats', function (Blueprint $t): void {
            $t->string('name', 64)->primary();
            $t->timestamp('ran_at', 6);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('heartbeats');
        Schema::table('alert_notifications', fn (Blueprint $t) => $t->dropColumn(['pending', 'body', 'attempts']));
    }
};
