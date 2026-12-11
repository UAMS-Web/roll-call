<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** A concurrent index cannot be built inside a transaction. */
    public $withinTransaction = false;

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        // The session census looks up the login and logout events of each session it opens or closes.
        // Without this index each lookup read every event the install had ever sent.
        // A concurrent build that fails leaves an invalid index under this name, and the migration runs
        // again. Drop it first: IF NOT EXISTS would keep the invalid one, which serves no query.
        DB::statement('DROP INDEX CONCURRENTLY IF EXISTS events_session_lookup');
        DB::statement("CREATE INDEX CONCURRENTLY events_session_lookup ON events (install_id, (meta->>'session')) WHERE event IN ('login.success', 'logout')");
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP INDEX CONCURRENTLY IF EXISTS events_session_lookup');
        }
    }
};
