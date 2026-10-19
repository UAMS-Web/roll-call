<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Set in the INSERT at ingest, never by UPDATE. Adding nullable columns rewrites no existing row;
        // rows from before this migration keep null and are reported as unhashed (DECISIONS.md 152).
        Schema::table('events', function (Blueprint $t): void {
            $t->unsignedInteger('batch_position')->nullable();
            $t->char('row_hash', 64)->nullable();
            $t->index(['batch_id', 'batch_position']);
        });

        Schema::table('batches', function (Blueprint $t): void {
            // One entry per stored row: [position, class, occurred_at, row_hash]; the digest is over these.
            $t->jsonb('row_index')->nullable();
            $t->char('events_digest', 64)->nullable();
            $t->unsignedInteger('event_count')->nullable();
        });

        if (DB::getDriverName() === 'pgsql') {
            // The app login may update batches (status, payload), so the integrity fields are sealed here:
            // the body hash and signature never change, and the digest, index, and count are written once.
            DB::unprepared(<<<'SQL'
                CREATE OR REPLACE FUNCTION rollcall_batch_sealed() RETURNS trigger AS $$
                BEGIN
                    IF NEW.body_hash IS DISTINCT FROM OLD.body_hash
                        OR NEW.signature IS DISTINCT FROM OLD.signature
                        OR (OLD.events_digest IS NOT NULL AND (
                            NEW.events_digest IS DISTINCT FROM OLD.events_digest
                            OR NEW.event_count IS DISTINCT FROM OLD.event_count
                            OR NEW.row_index IS DISTINCT FROM OLD.row_index)) THEN
                        RAISE EXCEPTION 'roll call: the integrity fields of batch % are sealed', OLD.id;
                    END IF;
                    RETURN NEW;
                END;
                $$ LANGUAGE plpgsql;

                CREATE TRIGGER batches_sealed
                    BEFORE UPDATE ON batches
                    FOR EACH ROW EXECUTE FUNCTION rollcall_batch_sealed();
            SQL);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('DROP TRIGGER IF EXISTS batches_sealed ON batches; DROP FUNCTION IF EXISTS rollcall_batch_sealed();');
        }

        Schema::table('batches', function (Blueprint $t): void {
            $t->dropColumn(['row_index', 'events_digest', 'event_count']);
        });

        Schema::table('events', function (Blueprint $t): void {
            $t->dropIndex(['batch_id', 'batch_position']);
            $t->dropColumn(['batch_position', 'row_hash']);
        });
    }
};
