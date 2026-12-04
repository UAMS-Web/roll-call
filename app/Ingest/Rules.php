<?php

namespace App\Ingest;

use App\Support\Value;

/**
 * Validation rules for the four ingest streams. See docs/api.md.
 *
 * The types below describe what these rules (with the extra checks) let through, so that code reading
 * a validated body is checked against them. A rule that changes changes its type here too. They claim
 * no more than the validator does: `integer` and `boolean` accept other scalars. A blank string is read
 * as null before validation (IngestGate::readBlanksAsNull), so no field named here can hold one.
 *
 * @phpstan-type EventRow array{event_id: string, blog_id: scalar, event: string, occurred_at: string, user_id?: scalar|null, user_login?: string|null, user_email_hash?: string|null, roles?: mixed, ip?: string|null, user_agent?: string|null, request_id?: string|null, actor_id?: scalar|null, object_type?: string|null, object_id?: int|string|null, object_label?: string|null, meta?: mixed}
 * @phpstan-type EventsBody array{events: list<EventRow>}
 * @phpstan-type RolesByBlog array<array-key, array<array-key, string>>
 * @phpstan-type SessionRow array{user_id: scalar, user_login?: string|null, user_email_hash?: string|null, roles_by_blog?: RolesByBlog|null, is_super_admin?: scalar|null, token_hash: string, login_at?: string|null, expires_at?: string|null, ip?: string|null, user_agent?: string|null, last_seen_at?: string|null}
 * @phpstan-type SessionsBody array{census: array{taken_at: string, complete: scalar}, sessions: list<SessionRow>}
 * @phpstan-type AccountRow array{user_id: scalar, user_login?: string|null, display_name?: string|null, user_email_hash?: string|null, registered_at?: string|null, last_login_at?: string|null, roles_by_blog?: RolesByBlog|null, is_super_admin?: scalar|null, unfiltered_html_blogs?: mixed, app_passwords?: mixed}
 * @phpstan-type AccountsBody array{roster: array{id: string, taken_at: string, page: scalar, pages: scalar}, accounts: list<AccountRow>}
 * @phpstan-type HealthBody array{sent_at: string, agent_version: string, wp_version?: string|null, php_version?: string|null, multisite: scalar, queue_depth: scalar, oldest_queued_at?: string|null, last_ship_at?: string|null, last_error?: string|null, blocklist_version?: string|null, disabled_classes?: mixed, sites: list<array{blog_id: scalar, name?: string|null, url?: string|null}>}
 */
class Rules
{
    /** @var list<string> Event classes the agent lets a network administrator switch off (DECISIONS.md 122). */
    public const SWITCHABLE_CLASSES = ['content', 'platform', 'integration'];

    public const TIMESTAMP = 'regex:/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,6})?(Z|[+-]00:00)$/';

    /**
     * @return array<string, mixed>
     */
    public static function envelope(): array
    {
        return [
            'schema' => [
                'required',
                // `in:1` already refuses everything this would.
                // @pest-mutate-ignore: RemoveArrayItem
                'integer',
                'in:1',
            ],
            'sequence' => ['required', 'integer', 'min:1'],
            'sent_at' => self::timestamp('required'),
            'agent_version' => ['required', 'string', 'max:32'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function events(): array
    {
        return self::envelope() + [
            'events' => self::listOf('present', 'max:'.Value::string(config('rollcall.ingest.max_events'))),
            'events.*' => ['array:event_id,blog_id,event,occurred_at,user_id,user_login,user_email_hash,roles,ip,user_agent,request_id,actor_id,object_type,object_id,object_label,meta'],
            'events.*.event_id' => ['required', 'uuid'],
            'events.*.blog_id' => ['required', 'integer', 'min:1'],
            'events.*.event' => ['required', 'string', 'regex:/^[a-z0-9_.]{3,64}$/'],
            'events.*.occurred_at' => self::timestamp('required'),
            'events.*.user_id' => ['nullable', 'integer', 'min:0'],
            'events.*.user_login' => ['nullable', 'string', 'max:60'],
            'events.*.user_email_hash' => self::hash('nullable'),
            'events.*.roles' => self::listOf('nullable', 'max:20'),
            'events.*.roles.*' => ['string', 'max:64'],
            'events.*.ip' => ['nullable', 'ip'],
            'events.*.user_agent' => ['nullable', 'string', 'max:512'],
            'events.*.request_id' => ['nullable', 'string', 'max:64'],
            'events.*.actor_id' => ['nullable', 'integer', 'min:0'],
            'events.*.object_type' => ['nullable', 'string', 'max:32'],
            'events.*.object_id' => [
                // A null passes `max:64` with or without this.
                // @pest-mutate-ignore: RemoveArrayItem
                'nullable',
                'max:64',
            ],
            'events.*.object_label' => ['nullable', 'string', 'max:255'],
            'events.*.meta' => ['nullable', 'array'],
        ];
    }

    /**
     * Checks that are awkward as validation rules. Returns field => reason.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, string>
     */
    public static function eventExtras(array $data): array
    {
        $failed = [];
        $maxMeta = Value::int(config('rollcall.ingest.max_meta_bytes'));

        // The rules require a list of arrays here; the fields inside are what this method still checks.
        /** @var list<array<string, mixed>> $items */
        $items = $data['events'];

        foreach ($items as $i => $event) {
            if (isset($event['object_id']) && ! is_string($event['object_id']) && ! is_int($event['object_id'])) {
                $failed["events.$i.object_id"] = 'scalar';
            }

            // A failed encoding is `false`, which is as long as the empty string; the cast is for the type.
            // @pest-mutate-ignore: RemoveStringCast
            if (isset($event['meta']) && strlen((string) json_encode($event['meta'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) > $maxMeta) {
                $failed["events.$i.meta"] = 'size';
            }
        }

        return $failed;
    }

    /**
     * @return array<string, mixed>
     */
    public static function sessions(): array
    {
        return self::envelope() + [
            'census' => ['required', 'array:taken_at,complete'],
            'census.taken_at' => self::timestamp('required'),
            'census.complete' => ['required', 'boolean'],
            'sessions' => self::listOf('present', 'max:'.Value::string(config('rollcall.ingest.max_sessions'))),
            'sessions.*' => ['array:user_id,user_login,user_email_hash,roles_by_blog,is_super_admin,token_hash,login_at,expires_at,ip,user_agent,last_seen_at'],
            'sessions.*.user_id' => ['required', 'integer', 'min:1'],
            'sessions.*.user_login' => ['nullable', 'string', 'max:60'],
            'sessions.*.user_email_hash' => self::hash('nullable'),
            'sessions.*.roles_by_blog' => ['nullable', 'array'],
            'sessions.*.is_super_admin' => ['nullable', 'boolean'],
            'sessions.*.token_hash' => self::hash('required'),
            'sessions.*.login_at' => self::timestamp('nullable'),
            'sessions.*.expires_at' => self::timestamp('nullable'),
            'sessions.*.ip' => ['nullable', 'ip'],
            'sessions.*.user_agent' => ['nullable', 'string', 'max:512'],
            'sessions.*.last_seen_at' => self::timestamp('nullable'),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, string>
     */
    public static function sessionExtras(array $data): array
    {
        $failed = [];

        // The rules require a list of arrays here; the fields inside are what this method still checks.
        /** @var list<array<string, mixed>> $items */
        $items = $data['sessions'];

        foreach ($items as $i => $session) {
            foreach ((array) ($session['roles_by_blog'] ?? []) as $blogId => $roles) {
                if (! ctype_digit((string) $blogId) || ! is_array($roles) || count(array_filter($roles, fn ($r): bool => ! is_string($r) || strlen($r) > 64)) > 0) {
                    $failed["sessions.$i.roles_by_blog"] = 'shape';
                }
            }
        }

        return $failed;
    }

    /**
     * @return array<string, mixed>
     */
    public static function accounts(): array
    {
        return self::envelope() + [
            'roster' => ['required', 'array:id,taken_at,page,pages'],
            'roster.id' => ['required', 'uuid'],
            'roster.taken_at' => self::timestamp('required'),
            'roster.page' => ['required', 'integer', 'min:1', 'lte:roster.pages'],
            'roster.pages' => ['required', 'integer', 'min:1', 'max:1000'],
            'accounts' => self::listOf('present', 'max:1000'),
            'accounts.*' => ['array:user_id,user_login,display_name,user_email_hash,registered_at,last_login_at,roles_by_blog,is_super_admin,unfiltered_html_blogs,app_passwords'],
            'accounts.*.user_id' => ['required', 'integer', 'min:1'],
            'accounts.*.user_login' => ['nullable', 'string', 'max:60'],
            'accounts.*.display_name' => ['nullable', 'string', 'max:250'],
            'accounts.*.user_email_hash' => self::hash('nullable'),
            'accounts.*.registered_at' => self::timestamp('nullable'),
            'accounts.*.last_login_at' => self::timestamp('nullable'),
            'accounts.*.roles_by_blog' => ['nullable', 'array'],
            'accounts.*.is_super_admin' => ['nullable', 'boolean'],
            'accounts.*.unfiltered_html_blogs' => self::listOf('nullable'),
            'accounts.*.unfiltered_html_blogs.*' => ['integer', 'min:1'],
            'accounts.*.app_passwords' => ['nullable', 'array:count,last_used_at'],
            'accounts.*.app_passwords.count' => ['nullable', 'integer', 'min:0'],
            'accounts.*.app_passwords.last_used_at' => self::timestamp('nullable'),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, string>
     */
    public static function accountExtras(array $data): array
    {
        $failed = [];

        // The rules require a list of arrays here; the fields inside are what this method still checks.
        /** @var list<array<string, mixed>> $items */
        $items = $data['accounts'];

        foreach ($items as $i => $account) {
            foreach ((array) ($account['roles_by_blog'] ?? []) as $blogId => $roles) {
                if (! ctype_digit((string) $blogId) || ! is_array($roles) || count(array_filter($roles, fn ($r): bool => ! is_string($r) || strlen($r) > 64)) > 0) {
                    $failed["accounts.$i.roles_by_blog"] = 'shape';
                }
            }
        }

        return $failed;
    }

    /**
     * @return array<string, mixed>
     */
    public static function health(): array
    {
        return self::envelope() + [
            'wp_version' => ['nullable', 'string', 'max:32'],
            'php_version' => ['nullable', 'string', 'max:32'],
            'multisite' => ['required', 'boolean'],
            'queue_depth' => ['required', 'integer', 'min:0'],
            'oldest_queued_at' => self::timestamp('nullable'),
            'last_ship_at' => self::timestamp('nullable'),
            'last_error' => ['nullable', 'string', 'max:2000'],
            'blocklist_version' => ['nullable', 'string', 'max:64'],
            'disabled_classes' => self::listOf('nullable', 'max:'.count(self::SWITCHABLE_CLASSES)),
            'disabled_classes.*' => ['string', 'distinct', 'in:'.implode(',', self::SWITCHABLE_CLASSES)],
            'sites' => self::listOf('present', 'max:5000'),
            'sites.*.blog_id' => ['required', 'integer', 'min:1'],
            'sites.*.name' => ['nullable', 'string', 'max:255'],
            'sites.*.url' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * A UTC timestamp that is also a real moment.
     *
     * @return list<mixed>
     */
    private static function timestamp(string $presence): array
    {
        return [
            $presence,
            // `ValidTimestamp` already refuses a value that is not a string.
            // @pest-mutate-ignore: RemoveArrayItem
            'string',
            self::TIMESTAMP,
            new ValidTimestamp,
        ];
    }

    /**
     * A SHA-256 hex digest.
     *
     * @return list<string>
     */
    private static function hash(string $presence): array
    {
        return [
            $presence,
            // The pattern already refuses a value that is not a string.
            // @pest-mutate-ignore: RemoveArrayItem
            'string',
            'regex:/^[0-9a-f]{64}$/',
        ];
    }

    /**
     * A JSON array, not an object, followed by any further rules.
     *
     * @return list<string>
     */
    private static function listOf(string $presence, string ...$more): array
    {
        return [
            $presence,
            // `list` already refuses everything this would.
            // @pest-mutate-ignore: RemoveArrayItem
            'array',
            'list',
            // No caller names an argument, so the values are already a list; the analyzer cannot know that.
            // @pest-mutate-ignore: UnwrapArrayValues
            ...array_values($more),
        ];
    }
}
