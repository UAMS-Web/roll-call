<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('batches', function (Blueprint $table): void {
            $table->char('id', 26)->primary();
            $table->foreignId('install_id')->constrained()->restrictOnDelete();
            $table->string('stream', 16);
            $table->unsignedBigInteger('sequence');
            $table->char('body_hash', 64);
            $table->char('signature', 64);
            $table->unsignedInteger('item_count')->default(0);
            $table->unsignedInteger('stripped_meta_keys')->default(0);
            $table->timestamp('sent_at', 6)->nullable();
            $table->timestamp('received_at', 6);
            $table->string('agent_version', 32)->nullable();
            // Decoded body, kept only until the batch is processed.
            $table->jsonb('payload')->nullable();
            $table->string('status', 16)->default('pending');
            $table->timestamp('processed_at', 6)->nullable();
            $table->text('error')->nullable();
            $table->unique(['install_id', 'body_hash']);
            $table->unique(['install_id', 'stream', 'sequence']);
        });

        Schema::create('events', function (Blueprint $table): void {
            $table->id();
            $table->uuid('event_uuid');
            $table->foreignId('install_id')->constrained()->restrictOnDelete();
            $table->foreignId('site_id')->constrained()->restrictOnDelete();
            $table->char('batch_id', 26);
            $table->foreign('batch_id')->references('id')->on('batches')->restrictOnDelete();
            // Identity is reached through the account, so a later identity merge never rewrites events.
            $table->foreignId('account_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('event', 64);
            $table->string('event_class', 16);
            $table->timestamp('occurred_at', 6);
            $table->timestamp('received_at', 6);
            $table->unsignedBigInteger('wp_user_id')->nullable();
            $table->string('user_login', 60)->nullable();
            $table->char('user_email_hash', 64)->nullable();
            $table->jsonb('roles')->nullable();
            $table->string('ip', 45)->nullable();
            $table->char('ip_hash', 64)->nullable();
            $table->string('ip_class', 16)->default('unknown');
            $table->string('user_agent', 512)->nullable();
            $table->string('ua_family', 32)->nullable();
            $table->string('ua_os', 32)->nullable();
            $table->string('request_id', 64)->nullable();
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->string('object_type', 32)->nullable();
            $table->string('object_id', 64)->nullable();
            $table->string('object_label', 255)->nullable();
            $table->jsonb('meta')->nullable();

            $table->unique(['install_id', 'event_uuid']);
            $table->index('occurred_at');
            $table->index(['install_id', 'occurred_at']);
            $table->index(['site_id', 'occurred_at']);
            $table->index(['event', 'occurred_at']);
            $table->index(['account_id', 'occurred_at']);
            $table->index(['install_id', 'wp_user_id', 'occurred_at']);
            $table->index(['ip', 'occurred_at']);
        });

        if (DB::getDriverName() === 'pgsql') {
            // Append-only, enforced by the database. Retention jobs set rollcall.retention = 'on'
            // for their own transaction; nothing else can update or delete an event row.
            DB::unprepared(<<<'SQL'
                CREATE OR REPLACE FUNCTION rollcall_append_only() RETURNS trigger AS $$
                BEGIN
                    IF coalesce(current_setting('rollcall.retention', true), '') = 'on' THEN
                        IF TG_OP = 'DELETE' THEN RETURN OLD; END IF;
                        RETURN NEW;
                    END IF;
                    RAISE EXCEPTION 'roll call: % on % is not allowed (append-only)', TG_OP, TG_TABLE_NAME;
                END;
                $$ LANGUAGE plpgsql;

                CREATE TRIGGER events_append_only
                    BEFORE UPDATE OR DELETE ON events
                    FOR EACH ROW EXECUTE FUNCTION rollcall_append_only();

                CREATE TRIGGER events_no_truncate
                    BEFORE TRUNCATE ON events
                    FOR EACH STATEMENT EXECUTE FUNCTION rollcall_append_only();
            SQL);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('DROP TRIGGER IF EXISTS events_no_truncate ON events; DROP TRIGGER IF EXISTS events_append_only ON events;');
        }

        Schema::dropIfExists('events');
        Schema::dropIfExists('batches');
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('DROP FUNCTION IF EXISTS rollcall_append_only();');
        }
    }
};
