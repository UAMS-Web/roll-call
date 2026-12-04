<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\DashboardAudit;
use App\Support\AccountLists;
use App\Support\Scope;
use App\Support\Value;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * CSV of one Accounts list. Operators and reviewers only; auditors cannot export. Every export is audited.
 */
class AccountExportController extends Controller
{
    public function __invoke(Request $request): StreamedResponse
    {
        // A missing or empty name finds no list, and a name that is an array is a server error either way.
        // @pest-mutate-ignore: RemoveStringCast, EmptyStringToNotEmpty
        $list = (string) $request->query('list', '');
        abort_unless(array_key_exists($list, AccountLists::LISTS), 404);

        $scope = Scope::current();
        $accounts = AccountLists::get($list, $scope);
        $tz = Value::string(config('rollcall.display_timezone'));

        DashboardAudit::record('export', 'accounts:'.$list, ['rows' => $accounts->count(), 'scope' => $scope->value() ?: 'all']);

        $filename = 'roll-call-accounts-'.$list.'-'.now()->setTimezone($tz)->format('Y-m-d').'.csv';

        return response()->streamDownload(function () use ($accounts, $tz): void {
            $out = fopen('php://output', 'w');
            // fopen returns a stream here, which is neither false nor true.
            // @pest-mutate-ignore: FalseToTrue
            if ($out === false) {
                throw new \RuntimeException('Unable to open output stream for CSV export.');
            }

            fputcsv($out, ['person', 'install', 'wp_user_id', 'login', 'display_name', 'roles_by_site', 'super_admin', 'registered', 'last_login', 'app_passwords', 'app_password_last_used'], escape: '');
            foreach ($accounts as $a) {
                /** @var Account $a */
                fputcsv($out, [
                    self::cell($a->identity?->label() ?? ''),
                    self::cell($a->install->name),
                    $a->wp_user_id,
                    self::cell((string) $a->user_login),
                    self::cell((string) $a->display_name),
                    self::cell(collect($a->roles_by_blog ?? [])->filter()->map(fn ($r, $blog): string => $blog.':'.implode('|', $r))->implode(' ')),
                    $a->is_super_admin ? 'yes' : 'no',
                    $a->registered_at?->setTimezone($tz)->format('Y-m-d'),
                    $a->last_login_at?->setTimezone($tz)->format('Y-m-d H:i'),
                    $a->app_password_count,
                    $a->app_password_last_used_at?->setTimezone($tz)->format('Y-m-d H:i'),
                ], escape: '');
            }

            // PHP closes the output stream when the request ends.
            // @pest-mutate-ignore: RemoveFunctionCall
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * Neutralizes spreadsheet formulas in text cells.
     */
    private static function cell(string $value): string
    {
        return preg_match('/^[=+\-@\t\r]/', $value) === 1 ? "'".$value : $value;
    }
}
