<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Every hub sign-in, page view, and dashboard action. Append-only like events.
        Schema::create('dashboard_audit', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('action', 32);
            $table->string('target', 255)->nullable();
            $table->jsonb('detail')->nullable();
            $table->string('ip', 45)->nullable();
            $table->string('user_agent', 512)->nullable();
            $table->timestamp('occurred_at', 6);
            $table->index(['user_id', 'occurred_at']);
            $table->index('occurred_at');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER dashboard_audit_append_only
                    BEFORE UPDATE OR DELETE ON dashboard_audit
                    FOR EACH ROW EXECUTE FUNCTION rollcall_append_only();
            SQL);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('DROP TRIGGER IF EXISTS dashboard_audit_append_only ON dashboard_audit;');
        }

        Schema::dropIfExists('dashboard_audit');
    }
};
