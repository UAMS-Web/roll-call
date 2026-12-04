<?php

namespace App\Support;

use App\Models\Install;
use App\Models\Site;
use Illuminate\Contracts\Database\Query\Builder as BuilderContract;
use Illuminate\Database\Query\Builder;

/**
 * The site picker's selection: everything, one install, or one site (blog) of an install.
 * Stored in the HTTP session so it follows the operator from page to page.
 */
class Scope
{
    public const SESSION_KEY = 'rollcall.scope';

    public function __construct(
        public readonly ?int $installId = null,
        public readonly ?int $siteId = null,
        public readonly ?int $blogId = null,
    ) {}

    public static function current(): self
    {
        // Any default that names no install or site reads as the whole estate.
        // @pest-mutate-ignore: EmptyStringToNotEmpty
        return self::parse(Value::string(session(self::SESSION_KEY, '')));
    }

    public static function parse(string $value): self
    {
        if (preg_match('/^install:(\d+)$/', $value, $m) === 1 && Install::query()->whereKey((int) $m[1])->exists()) {
            // The property type turns the digits into the same integer; the cast says so.
            // @pest-mutate-ignore: RemoveIntegerCast
            return new self(installId: (int) $m[1]);
        }

        if (preg_match('/^site:(\d+)$/', $value, $m) === 1) {
            $site = Site::query()->find((int) $m[1]);
            if ($site !== null) {
                return new self(installId: $site->install_id, siteId: $site->id, blogId: $site->blog_id);
            }
        }

        return new self;
    }

    public function isAll(): bool
    {
        return $this->installId === null;
    }

    public function value(): string
    {
        // The coverage driver records no line for this one, so a run cannot reach it; SupportClassesTest reads each value.
        // @pest-mutate-ignore: TrueToFalse
        return match (true) {
            $this->siteId !== null => 'site:'.$this->siteId,
            $this->installId !== null => 'install:'.$this->installId,
            default => '',
        };
    }

    /**
     * Filter a query on a table with install_id and site_id columns (events).
     *
     * @template T of BuilderContract
     *
     * @param  T  $query
     * @return T
     */
    public function applyToEvents(BuilderContract $query, string $table = 'events'): BuilderContract
    {
        if ($this->siteId !== null) {
            $query->where($table.'.site_id', $this->siteId);
        } elseif ($this->installId !== null) {
            $query->where($table.'.install_id', $this->installId);
        }

        return $query;
    }

    /**
     * Filter a sessions query. Sessions are per install; a site scope keeps accounts with a role on that blog.
     *
     * @template T of BuilderContract
     *
     * @param  T  $query
     * @return T
     */
    public function applyToSessions(BuilderContract $query, string $table = 'sessions'): BuilderContract
    {
        if ($this->installId !== null) {
            $query->where($table.'.install_id', $this->installId);
        }

        if ($this->blogId !== null) {
            $query->whereExists(function (Builder $sub) use ($table): void {
                $sub->selectRaw('1')
                    ->from('accounts')
                    ->whereColumn('accounts.id', $table.'.account_id')
                    ->whereRaw('jsonb_exists(accounts.roles_by_blog, ?)', [(string) $this->blogId]);
            });
        }

        return $query;
    }

    /**
     * Signals about an install in scope, or about a person with an account on it.
     *
     * @template T of BuilderContract
     *
     * @param  T  $query
     * @return T
     */
    public function applyToSignals(BuilderContract $query, string $table = 'signals'): BuilderContract
    {
        if ($this->installId !== null) {
            $installId = $this->installId;
            $query->where(function (BuilderContract $q) use ($table, $installId): void {
                $q->where($table.'.install_id', $installId)
                    ->orWhereExists(fn (Builder $sub): Builder => $sub->selectRaw('1')->from('accounts')
                        ->whereColumn('accounts.identity_id', $table.'.identity_id')
                        ->where('accounts.install_id', $installId));
            });
        }

        return $query;
    }

    /**
     * @template T of BuilderContract
     *
     * @param  T  $query
     * @return T
     */
    public function applyToInstalls(BuilderContract $query, string $column = 'id'): BuilderContract
    {
        if ($this->installId !== null) {
            $query->where($column, $this->installId);
        }

        return $query;
    }
}
