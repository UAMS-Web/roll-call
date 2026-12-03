<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\Value;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Gives the app's database login what it needs and nothing more: read and write on most tables,
 * but only read and add on events and dashboard_audit. Run as the owner after every migrate.
 */
class DbGrant extends Command
{
    protected $signature = 'rollcall:db-grant {--app-role= : The app login (default: DB_USERNAME)}';

    protected $description = 'Grant the app database login its permissions (events and dashboard_audit: read and add only)';

    /** @var list<string> Tables the app may read and add to, never change or delete. */
    public const APPEND_ONLY = ['events', 'dashboard_audit'];

    public function handle(): int
    {
        $owner = DB::connection(Value::string(config('rollcall.owner_connection')));
        $app = Value::string($this->option('app-role') ?: config('database.connections.pgsql.username'));

        if ($owner->getDriverName() !== 'pgsql') {
            $this->error('This command is for PostgreSQL.');

            return self::FAILURE;
        }

        if (preg_match('/^[a-z_][a-z0-9_]{0,62}$/', $app) !== 1) {
            $this->error('The app login name must be lowercase letters, digits, and underscores.');

            return self::FAILURE;
        }

        $current = Value::string(data_get($owner->selectOne('select current_user as u'), 'u'));
        if ($app === $current) {
            $this->warn("The app login and the owner login are both \"{$app}\". Nothing to grant: set DB_OWNER_USERNAME to a separate login first.");

            return self::SUCCESS;
        }

        if ($owner->selectOne('select 1 as ok from pg_roles where rolname = ?', [$app]) === null) {
            $this->error("No database login named \"{$app}\". Create it first (see docs/deploy-forge.md).");

            return self::FAILURE;
        }

        $role = '"'.$app.'"';
        $appendOnly = implode(', ', array_map(fn (string $t): string => '"'.$t.'"', self::APPEND_ONLY));
        $statements = [
            "grant usage on schema public to {$role}",
            "grant select, insert, update, delete on all tables in schema public to {$role}",
            "revoke update, delete, truncate on {$appendOnly} from {$role}",
            "revoke truncate on all tables in schema public from {$role}",
            "grant usage, select on all sequences in schema public to {$role}",
        ];

        $owner->transaction(function () use ($owner, $statements): void {
            foreach ($statements as $sql) {
                $owner->statement($sql);
            }
        });

        $this->info("Granted \"{$app}\": read and write on all tables except ".implode(' and ', self::APPEND_ONLY).', which it can only read and add to.');

        return self::SUCCESS;
    }
}
