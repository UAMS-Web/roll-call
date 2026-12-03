<?php

namespace Database\Seeders;

use App\Models\ActivitySample;
use App\Models\Batch;
use App\Models\Event;
use App\Models\HealthPing;
use App\Models\Identity;
use App\Models\IdentityEmailHash;
use App\Models\Install;
use App\Models\KnownNetwork;
use App\Models\Session;
use App\Models\Site;
use App\Services\IpClassifier;
use App\Services\SignalEngine;
use App\Services\UserAgentParser;
use App\Support\EventDigest;
use App\Support\Value;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Two weeks of plausible demo data across five invented installs.
 *
 * Everything here is made up: people, logins, example.org addresses, site names, and IPs from the
 * documentation ranges 192.0.2.0/24, 198.51.100.0/24, and 203.0.113.0/24 only.
 *
 * @phpstan-type Person array{name: string, login: string, hash: string, identity: int, office_ip: string, home_ip: string, ua: string, mobile_ua: string, installs: array<int, int>, activity: float, wp_ids: array<int, int>, roles: array<int, array<array-key, list<string>>>, shared?: bool}
 * @phpstan-type Row array{install_id: int, occurred_at: string, received_at: string}&array<string, mixed>
 */
class DemoEstateSeeder extends Seeder
{
    private const string TZ = 'America/Chicago';

    private IpClassifier $ips;

    private UserAgentParser $uas;

    /** @var array<int, array{install: Install, sites: array<int, Site>, seq: int}> */
    private array $estate = [];

    /** @var array<string, Person> */
    private array $people = [];

    /** @var array<string, int> install_id:wp_user_id => account id */
    private array $accounts = [];

    /** @var list<Row> */
    private array $rows = [];

    private const array BROWSERS = [
        'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/129.0.0.0 Safari/537.36',
        'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/129.0.0.0 Safari/537.36 Edg/129.0.0.0',
        'Mozilla/5.0 (Macintosh; Intel Mac OS X 14_6) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.6 Safari/605.1.15',
        'Mozilla/5.0 (Macintosh; Intel Mac OS X 14.6; rv:130.0) Gecko/20100101 Firefox/130.0',
        'Mozilla/5.0 (iPhone; CPU iPhone OS 17_6 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.6 Mobile/15E148 Safari/604.1',
        'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/129.0.0.0 Mobile Safari/537.36',
    ];

    public function run(): void
    {
        if (Install::query()->where('is_demo', true)->exists()) {
            $this->command?->warn('Demo installs already exist. Run php artisan migrate:fresh --seed for a clean demo.');

            return;
        }

        mt_srand(20260928);
        $this->ips = app(IpClassifier::class);
        $this->uas = app(UserAgentParser::class);

        $this->networks();
        $this->installs();
        $this->peopleAndAccounts();

        $start = now()->setTimezone(self::TZ)->subDays(13)->startOfDay();
        for ($day = $start->copy(); $day->lte(now()); $day->addDay()) {
            $this->day($day->copy());
        }

        $this->bruteForceBurst();
        $this->identityAndPlatformEvents($start);
        $this->flush();

        $this->openSessions();
        $this->rosterOnlyAccounts();

        $this->activitySamples();
        $this->health();
        // The first three demo people are Web Services; then signals are computed over the whole demo period.
        Identity::query()->whereIn('display_name', ['Avery Lindqvist', 'Bennett Okoro', 'Camila Reyes-Hart'])->update(['is_web_services' => true]);
        $signals = app(SignalEngine::class)->run(null, now()->subDays(15));
        $this->command?->info(count($signals['created']).' demo signals computed (no alerts sent).');

        $this->command?->info(sprintf('Demo estate: %d installs, %d people, %d events.',
            count($this->estate), count($this->people), DB::table('events')->count()));
    }

    private function networks(): void
    {
        $networks = [
            ['192.0.2.0/25', 'Example main campus (demo)', 'uams'],
            ['192.0.2.128/26', 'Example VA partner (demo)', 'va'],
            ['192.0.2.192/26', "Example children's hospital partner (demo)", 'ach'],
            ['198.51.100.0/25', 'Example residential ISP (demo)', 'residential'],
            ['198.51.100.128/25', 'Example cloud host (demo)', 'hosting'],
            ['203.0.113.240/28', 'Example Tor exit list (demo)', 'tor'],
        ];
        foreach ($networks as [$cidr, $label, $class]) {
            KnownNetwork::create(['cidr' => $cidr, 'label' => $label, 'ip_class' => $class, 'notes' => 'Demo data. Replace with real ranges at deployment.']);
        }

        $this->ips->forget();
    }

    private function installs(): void
    {
        $defs = [
            ['Northwind Health', 'https://northwind.example.org', 'production', ['Northwind Health', 'Nursing', 'Pharmacy', 'Pediatrics', 'Patients and Guests']],
            ['Riverbend Research Portal', 'https://riverbend.example.org', 'production', ['Riverbend Research Portal']],
            ['Cedar Valley School of Nursing', 'https://cedarvalley.example.org', 'production', ['Cedar Valley School of Nursing', 'Admissions', 'Simulation Lab']],
            ['Lakeside Clinic Blog', 'https://lakeside.example.org', 'staging', ['Lakeside Clinic Blog']],
            ['Summit Foundation', 'https://summit.example.org', 'production', ['Summit Foundation']],
        ];

        foreach ($defs as $i => [$name, $url, $env, $siteNames]) {
            [$install] = Install::register(['name' => $name, 'url' => $url, 'environment' => $env, 'is_demo' => true]);
            $install->forceFill([
                'agent_version' => $i === 3 ? '0.0.9' : '0.1.0',
                'wp_version' => '6.8.2',
                'php_version' => $i === 3 ? '8.1.29' : '8.2.23',
                'is_multisite' => count($siteNames) > 1,
            ])->save();

            $sites = [];
            foreach ($siteNames as $j => $siteName) {
                $blogId = $j === 0 ? 1 : $j + 1;
                $path = $j === 0 ? '/' : '/'.Str::slug($siteName).'/';
                $sites[$blogId] = Site::create(['install_id' => $install->id, 'blog_id' => $blogId, 'name' => $siteName, 'url' => $url.$path]);
            }

            $this->estate[$install->id] = ['install' => $install, 'sites' => $sites, 'seq' => 0];
        }
    }

    private function peopleAndAccounts(): void
    {
        $names = [
            'Avery Lindqvist', 'Bennett Okoro', 'Camila Reyes-Hart', 'Dorian Pike', 'Elena Marsh', 'Farid Nasser',
            'Greta Holm', 'Hollis Tran', 'Imani Brooks', 'Jonah Whitfield', 'Keiko Arden', 'Lucas Fenwick',
            'Mira Castell', 'Nolan Voss', 'Opal Kincaid', 'Priya Sethna', 'Quentin Dale', 'Rosa Ibarra',
            'Silas Moreau', 'Tessa Quill', 'Umar Haddad', 'Vera Lockhart', 'Wes Calloway', 'Xiomara Bell',
            'Yusuf Adler', 'Zara Penrose', 'Dana Ellery', 'Marcus Thorne',
        ];
        $installIds = array_keys($this->estate);

        foreach ($names as $i => $name) {
            [$first, $last] = explode(' ', $name, 2);
            $login = strtolower($first[0].preg_replace('/[^a-z]/i', '', $last));
            $email = $login.'@example.org';
            $hash = hash_hmac('sha256', $email, Value::string(config('rollcall.email_salt')));
            $identity = $this->identity($hash, $name);

            // Most people work on one or two installs; a few Web Services people are everywhere.
            $homeInstalls = $i < 3 ? $installIds : array_values(array_unique([$installIds[$i % 5], $installIds[($i * 3 + 1) % 5]]));
            if ($i % 4 === 0 && $i >= 3) {
                $homeInstalls = [$installIds[$i % 5]];
            }

            $this->people[$login] = [
                'name' => $name,
                'login' => $login,
                'hash' => $hash,
                'identity' => $identity->id,
                'office_ip' => '192.0.2.'.(10 + $i),
                'home_ip' => '198.51.100.'.(20 + $i * 3),
                'ua' => self::BROWSERS[$i % 4],
                'mobile_ua' => self::BROWSERS[4 + ($i % 2)],
                'installs' => $homeInstalls,
                'activity' => $i < 3 ? 0.95 : ($i % 5 === 0 ? 0.25 : 0.7),
                'wp_ids' => [],
                'roles' => [],
            ];

            foreach ($homeInstalls as $k => $installId) {
                $wpId = 100 + $i * 7 + $k;
                $sites = $this->estate[$installId]['sites'];
                $role = $i < 3 ? 'administrator' : (['editor', 'author', 'editor', 'contributor'][$i % 4]);
                $rolesByBlog = [];
                foreach (array_keys($sites) as $n => $blogId) {
                    if ($i < 3 || $n === 0 || ($i + $n) % 3 === 0) {
                        $rolesByBlog[(string) $blogId] = [$role];
                    }
                }

                $this->people[$login]['wp_ids'][$installId] = $wpId;
                $this->people[$login]['roles'][$installId] = $rolesByBlog;
                $this->accounts[$installId.':'.$wpId] = (int) DB::table('accounts')->insertGetId([
                    'install_id' => $installId,
                    'wp_user_id' => $wpId,
                    'identity_id' => $identity->id,
                    'user_login' => $login,
                    'display_name' => $name,
                    'email_hash' => $hash,
                    'roles_by_blog' => json_encode($rolesByBlog),
                    'is_super_admin' => $i === 0 && $this->estate[$installId]['install']->is_multisite,
                    'registered_at' => now()->subDays(200 + ($i * 53) % 1800),
                    // Single sites: administrators and editors hold unfiltered_html by default. Multisite: super admins only.
                    'unfiltered_html_blogs' => json_encode($this->estate[$installId]['install']->is_multisite
                        ? ($i === 0 ? array_map(intval(...), array_keys($rolesByBlog)) : [])
                        : (in_array($role, ['administrator', 'editor'], true) ? [1] : [])),
                    'app_password_count' => $i < 3 ? 1 : ($i === 7 ? 2 : 0),
                    'app_password_last_used_at' => $i < 3 ? now()->subDays(2) : ($i === 7 ? now()->subDays(94) : null),
                    'first_seen_at' => now()->subDays(13),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }

        // One shared "team" account on Northwind: many IPs and browsers, the sharing pattern.
        $installId = $installIds[0];
        $teamHash = hash_hmac('sha256', 'webteam@example.org', Value::string(config('rollcall.email_salt')));
        $identity = $this->identity($teamHash, 'Web Team (shared)');
        $this->people['webteam'] = [
            'name' => 'Web Team (shared)', 'login' => 'webteam', 'hash' => $teamHash, 'identity' => $identity->id,
            'office_ip' => '192.0.2.90', 'home_ip' => '198.51.100.99', 'ua' => self::BROWSERS[0], 'mobile_ua' => self::BROWSERS[4],
            'installs' => [$installId], 'activity' => 1.0, 'shared' => true,
            'wp_ids' => [$installId => 900], 'roles' => [$installId => ['1' => ['editor']]],
        ];
        $this->accounts[$installId.':900'] = (int) DB::table('accounts')->insertGetId([
            'install_id' => $installId, 'wp_user_id' => 900, 'identity_id' => $identity->id, 'user_login' => 'webteam',
            'display_name' => 'Web Team', 'email_hash' => $teamHash, 'roles_by_blog' => json_encode(['1' => ['editor']]),
            'registered_at' => now()->subDays(1100), 'unfiltered_html_blogs' => json_encode([]),
            'first_seen_at' => now()->subDays(13), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * Invented locations for the documentation address ranges, so maps and travel rules have data.
     *
     * @return array{geo_country: string, geo_region: string|null, geo_city: string, geo_lat: float, geo_lon: float, asn: int, asn_org: string}|array{}
     */
    private function geo(?string $ip): array
    {
        if ($ip === null) {
            return [];
        }

        $last = (int) substr((string) strrchr($ip, '.'), 1);
        $home = [['Conway', 35.0887, -92.4421], ['Benton', 34.5645, -92.5868], ['Cabot', 34.9745, -92.0165], ['Bryant', 34.5959, -92.4890], ['Jacksonville', 34.8662, -92.1101]];
        $abroad = [['NL', null, 'Amsterdam', 52.3676, 4.9041], ['SG', null, 'Singapore', 1.3521, 103.8198], ['US', 'IL', 'Chicago', 41.8781, -87.6298]];

        [$country, $region, $city, $lat, $lon, $asn, $org] = match (true) {
            str_starts_with($ip, '192.0.2.') && $last < 128 => ['US', 'AR', 'Little Rock', 34.7465, -92.2896, 64501, 'Example University Network'],
            str_starts_with($ip, '192.0.2.') && $last < 192 => ['US', 'AR', 'North Little Rock', 34.7695, -92.2671, 64502, 'Example Veterans Network'],
            str_starts_with($ip, '192.0.2.') => ['US', 'AR', 'Little Rock', 34.7465, -92.2896, 64503, 'Example Childrens Hospital Network'],
            str_starts_with($ip, '198.51.100.') && $last < 128 => ['US', 'AR', ...$home[$last % 5], 64510, 'Example Cable Company'],
            str_starts_with($ip, '198.51.100.') => ['US', 'VA', 'Ashburn', 39.0438, -77.4874, 64520, 'Example Cloud Hosting'],
            $last >= 240 => ['DE', null, 'Frankfurt', 50.1109, 8.6821, 64530, 'Example Anonymizing Network'],
            default => [...$abroad[$last % 3], 64540, 'Example Hosting BV'],
        };

        return ['geo_country' => $country, 'geo_region' => $region, 'geo_city' => $city, 'geo_lat' => $lat, 'geo_lon' => $lon, 'asn' => $asn, 'asn_org' => $org];
    }

    private function identity(string $hash, string $name): Identity
    {
        $identity = Identity::create(['display_name' => $name]);
        IdentityEmailHash::create(['identity_id' => $identity->id, 'email_hash' => $hash]);

        return $identity;
    }

    /**
     * Accounts that only the daily roster knows about: never used, stale, or already deleted.
     */
    private function rosterOnlyAccounts(): void
    {
        $ids = array_keys($this->estate);
        $defs = [
            ['name' => 'Harper Quinlan', 'install' => 0, 'role' => 'editor', 'registered' => 40, 'last_login' => null, 'deleted' => false],
            ['name' => 'Ellis Norwood', 'install' => 1, 'role' => 'author', 'registered' => 700, 'last_login' => null, 'deleted' => false],
            ['name' => 'Rowan Castellan', 'install' => 4, 'role' => 'administrator', 'registered' => 900, 'last_login' => null, 'deleted' => false],
            ['name' => 'Sage Whitcombe', 'install' => 0, 'role' => 'editor', 'registered' => 1200, 'last_login' => 131, 'deleted' => false],
            ['name' => 'Tobin Achterberg', 'install' => 2, 'role' => 'administrator', 'registered' => 1500, 'last_login' => 205, 'deleted' => false],
            ['name' => 'Lena Marchetti', 'install' => 3, 'role' => 'contributor', 'registered' => 800, 'last_login' => 410, 'deleted' => false],
            ['name' => 'Otis Fairbanks', 'install' => 1, 'role' => 'editor', 'registered' => 600, 'last_login' => 150, 'deleted' => true],
        ];

        foreach ($defs as $n => $def) {
            $name = (string) $def['name'];
            $role = (string) $def['role'];
            $lastLogin = $def['last_login'];
            $deleted = (bool) $def['deleted'];
            $idx = (int) $def['install'];
            $registered = (int) $def['registered'];
            [$first, $last] = explode(' ', $name, 2);
            $login = strtolower($first[0].$last);
            $hash = hash_hmac('sha256', $login.'@example.org', Value::string(config('rollcall.email_salt')));
            $installId = $ids[$idx];
            $single = ! $this->estate[$installId]['install']->is_multisite;
            $deletedAt = $deleted ? now()->subDays(3) : null;

            DB::table('accounts')->insert([
                'install_id' => $installId,
                'wp_user_id' => 5000 + $n,
                'identity_id' => $this->identity($hash, $name)->id,
                'user_login' => $login,
                'display_name' => $name,
                'email_hash' => $hash,
                'roles_by_blog' => json_encode(['1' => [$role]]),
                'registered_at' => now()->subDays($registered),
                'last_login_at' => $lastLogin === null ? null : now()->subDays($lastLogin),
                'unfiltered_html_blogs' => json_encode($single && in_array($role, ['administrator', 'editor'], true) ? [1] : []),
                'app_password_count' => $name === 'Rowan Castellan' ? 1 : 0,
                'app_password_last_used_at' => null,
                'deleted_in_wp_at' => $deletedAt,
                'first_seen_at' => now()->subDays(13),
                'roster_seen_at' => $deletedAt === null ? now()->subHours(6) : $deletedAt->copy()->subDay(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        // Last login for everyone with events comes from their newest login.success.
        DB::statement("update accounts a set last_login_at = sub.last from (select account_id, max(occurred_at) as last from events where event = 'login.success' group by account_id) sub where sub.account_id = a.id");
        DB::table('installs')->where('is_demo', true)->update(['last_roster_at' => now()->subHours(6)]);
    }

    private function day(Carbon $day): void
    {
        $weekend = $day->isWeekend();

        foreach ($this->people as $person) {
            foreach ($person['installs'] as $installId) {
                $chance = $person['activity'] * ($weekend ? 0.15 : 1.0) / max(1, count($person['installs']) * 0.7);
                if (mt_rand() / mt_getrandmax() > $chance) {
                    continue;
                }

                $logins = ! empty($person['shared']) ? mt_rand(3, 6) : mt_rand(1, 2);
                for ($n = 0; $n < $logins; $n++) {
                    $evening = mt_rand(1, 10) === 1;
                    $at = $day->copy()->setTime($evening ? mt_rand(19, 22) : mt_rand(7, 17), mt_rand(0, 59), mt_rand(0, 59));
                    if ($at->isFuture()) {
                        continue;
                    }

                    if (! empty($person['shared'])) {
                        $ip = ['192.0.2.'.mt_rand(20, 60), '198.51.100.'.mt_rand(1, 120), '192.0.2.'.mt_rand(140, 180)][mt_rand(0, 2)];
                        $ua = self::BROWSERS[mt_rand(0, 5)];
                    } else {
                        $ip = $evening || $weekend ? $person['home_ip'] : $person['office_ip'];
                        $ua = $evening && mt_rand(0, 1) ? $person['mobile_ua'] : $person['ua'];
                    }

                    // A mistyped password now and then before the real login.
                    if (mt_rand(1, 12) === 1) {
                        $this->failed($installId, 1, $person['login'], true, $ip, $ua, $at->copy()->subSeconds(mt_rand(10, 50)), 'incorrect_password');
                    }

                    $this->event($installId, 1, 'login.success', $at, $person, $ip, $ua, meta: ['session' => hash('sha256', Str::random(32))]);

                    $closed = $at->copy()->addMinutes(mt_rand(15, 240));
                    if ($closed->isPast() && mt_rand(1, 3) === 1) {
                        $this->event($installId, 1, 'logout', $closed, $person, $ip, $ua);
                    }

                    $this->closedSession($installId, $person, $ip, $ua, $at, $closed);
                }
            }
        }

        // Background noise: scanners trying common usernames on every install.
        foreach (array_keys($this->estate) as $installId) {
            foreach (range(1, mt_rand(3, 12)) as $_) {
                $at = $day->copy()->setTime(mt_rand(0, 23), mt_rand(0, 59), mt_rand(0, 59));
                if ($at->isFuture()) {
                    continue;
                }

                $username = ['admin', 'administrator', 'test', 'wpadmin', 'root', 'editor', 'user'][mt_rand(0, 6)];
                $ip = '203.0.113.'.mt_rand(1, 120);
                $this->failed($installId, 1, $username, false, $ip, 'Mozilla/5.0 (compatible; scanner)', $at, 'invalid_username');
            }
        }
    }

    private function bruteForceBurst(): void
    {
        // Sixty attempts in ten minutes from one source against Riverbend, yesterday afternoon.
        $installId = array_keys($this->estate)[1];
        $at = now()->setTimezone(self::TZ)->subDay()->setTime(14, 5);
        foreach (range(1, 60) as $n) {
            $username = ['admin', 'avery', 'alindqvist', 'riverbend', 'webmaster'][$n % 5];
            $exists = $username === 'alindqvist';
            $this->failed($installId, 1, $username, $exists, '203.0.113.244', 'python-requests/2.32.3', $at->copy()->addSeconds($n * 10), $exists ? 'incorrect_password' : 'invalid_username');
        }
    }

    private function identityAndPlatformEvents(Carbon $start): void
    {
        $ids = array_keys($this->estate);
        $admin = $this->people['alindqvist'];
        $editor = $this->people['dpike'] ?? array_values($this->people)[3];
        $at = fn (int $days, int $hour) => $start->copy()->addDays($days)->setTime($hour, mt_rand(0, 59));

        $this->event($ids[0], 1, 'user.created', $at(2, 10), $admin, $admin['office_ip'], $admin['ua'], 'user', '4401', 'hdemo', actor: true);
        $this->event($ids[0], 3, 'user.added_to_site', $at(2, 10), $admin, $admin['office_ip'], $admin['ua'], 'user', '4401', 'hdemo', ['role' => 'editor'], actor: true);
        $this->event($ids[2], 1, 'user.role_changed', $at(5, 15), $admin, $admin['office_ip'], $admin['ua'], 'user', Value::string($editor['wp_ids'][$ids[2]] ?? 120), $editor['login'], ['from' => ['editor'], 'to' => ['administrator']], actor: true);
        $this->event($ids[1], 1, 'password.changed', $at(6, 9), $editor, $editor['office_ip'], $editor['ua'], meta: ['via' => 'profile']);
        $this->event($ids[1], 1, 'password.reset_requested', $at(8, 21), $editor, $editor['home_ip'], $editor['mobile_ua']);
        $this->event($ids[0], 1, 'app_password.created', $at(9, 11), $admin, $admin['office_ip'], $admin['ua'], 'app_password', 'a1b2c3', 'Deploy script', actor: false);
        $this->event($ids[0], 1, 'app_password.used', $at(9, 11), $admin, '198.51.100.140', 'WordPress/6.8.2; https://northwind.example.org', 'app_password', 'a1b2c3', 'Deploy script');
        $this->event($ids[4], 1, 'user.email_changed', $at(10, 14), $editor, $editor['office_ip'], $editor['ua'], meta: ['old_hash' => hash('sha256', 'old'), 'new_hash' => hash('sha256', 'new')]);
        $this->event($ids[0], 1, 'superadmin.granted', $at(11, 16), $admin, $admin['office_ip'], $admin['ua'], 'user', '4401', 'hdemo', actor: true);
        $this->event($ids[0], 1, 'superadmin.revoked', $at(11, 17), $admin, $admin['office_ip'], $admin['ua'], 'user', '4401', 'hdemo', actor: true);
        $this->event($ids[3], 1, 'plugin.activated', $at(4, 13), $admin, $admin['office_ip'], $admin['ua'], 'plugin', 'example-forms/example-forms.php', 'Example Forms');
        $this->event($ids[3], 1, 'plugin.updated', $at(7, 13), $admin, $admin['office_ip'], $admin['ua'], 'plugin', 'example-seo/example-seo.php', 'Example SEO');
        $this->event($ids[0], 3, 'post.published', $at(12, 10), $editor, $editor['office_ip'], $editor['ua'], 'post', '812', 'Flu Shot Clinic Hours');
        $this->event($ids[0], 3, 'post.updated', $at(12, 15), $editor, $editor['office_ip'], $editor['ua'], 'post', '812', 'Flu Shot Clinic Hours', ['changed' => ['title']]);

        // Impossible travel: Little Rock, then Amsterdam 35 minutes later.
        $traveler = $this->people['nvoss'] ?? array_values($this->people)[13];
        $tInstall = $traveler['installs'][0];
        $when = now()->setTimezone(self::TZ)->subDay()->setTime(10, 5);
        $this->event($tInstall, 1, 'login.success', $when, $traveler, $traveler['office_ip'], $traveler['ua'], meta: ['session' => hash('sha256', 'demo-travel-1')]);
        $this->event($tInstall, 1, 'login.success', $when->copy()->addMinutes(35), $traveler, '203.0.113.51', self::BROWSERS[3], meta: ['session' => hash('sha256', 'demo-travel-2')]);

        // A plugin installed by someone outside Web Services.
        $this->event($ids[4], 1, 'plugin.installed', now()->setTimezone(self::TZ)->subHours(5), $editor, $editor['office_ip'], $editor['ua'], 'plugin', 'example-slider/example-slider.php', 'Example Slider');
    }

    /**
     * @param  Person  $person
     * @param  array<string, mixed>  $meta
     */
    private function event(int $installId, int $blogId, string $name, Carbon $at, array $person, ?string $ip, ?string $ua, ?string $objectType = null, ?string $objectId = null, ?string $label = null, array $meta = [], bool $actor = false): void
    {
        $wpId = $person['wp_ids'][$installId] ?? null;
        $parsed = $this->uas->parse($ua);
        $site = $this->estate[$installId]['sites'][$blogId] ?? reset($this->estate[$installId]['sites']);
        if ($site === false) {
            throw new \RuntimeException("No site seeded for install {$installId}.");
        }

        $this->rows[] = [
            'event_uuid' => (string) Str::uuid(),
            'install_id' => $installId,
            'site_id' => $site->id,
            'account_id' => $wpId ? ($this->accounts[$installId.':'.$wpId] ?? null) : null,
            'event' => $name,
            'event_class' => Event::classFor($name),
            'occurred_at' => $at->copy()->utc()->format('Y-m-d H:i:s.u'),
            'received_at' => $at->copy()->utc()->addSeconds(mt_rand(20, 90))->format('Y-m-d H:i:s.u'),
            'wp_user_id' => $wpId,
            'user_login' => $person['login'],
            'user_email_hash' => $person['hash'],
            'roles' => json_encode($person['roles'][$installId][(string) $blogId] ?? []),
            'ip' => $ip,
            'ip_hash' => $this->ips->hash($ip),
            'ip_class' => $this->ips->classify($ip),
            ...$this->geo($ip),
            'user_agent' => $ua,
            'ua_family' => $parsed['family'],
            'ua_os' => $parsed['os'],
            'request_id' => Str::lower(Str::random(16)),
            'actor_id' => $actor ? $wpId : null,
            'object_type' => $objectType,
            'object_id' => $objectId,
            'object_label' => $label,
            'meta' => $meta === [] ? null : json_encode($meta),
        ];
    }

    private function failed(int $installId, int $blogId, string $username, bool $exists, string $ip, string $ua, Carbon $at, string $reason): void
    {
        // The agent sends an unknown, uncommon username as a fingerprint, never in full (DECISIONS.md 162).
        $common = ['admin', 'administrator', 'root', 'test', 'user', 'webmaster', 'editor', 'wpadmin'];
        if (! $exists && ! in_array($username, $common, true)) {
            $username = 'unknown-'.substr(hash('sha256', 'demo|'.$username), 0, 8);
        }

        $parsed = $this->uas->parse($ua);
        $this->rows[] = [
            'event_uuid' => (string) Str::uuid(),
            'install_id' => $installId,
            'site_id' => $this->estate[$installId]['sites'][$blogId]->id,
            'account_id' => null,
            'event' => 'login.failed',
            'event_class' => 'authentication',
            'occurred_at' => $at->copy()->utc()->format('Y-m-d H:i:s.u'),
            'received_at' => $at->copy()->utc()->addSeconds(mt_rand(20, 90))->format('Y-m-d H:i:s.u'),
            'wp_user_id' => null,
            'user_login' => null,
            'user_email_hash' => null,
            'roles' => json_encode([]),
            'ip' => $ip,
            'ip_hash' => $this->ips->hash($ip),
            'ip_class' => $this->ips->classify($ip),
            ...$this->geo($ip),
            'user_agent' => $ua,
            'ua_family' => $parsed['family'],
            'ua_os' => $parsed['os'],
            'request_id' => Str::lower(Str::random(16)),
            'actor_id' => null,
            'object_type' => null,
            'object_id' => null,
            'object_label' => null,
            'meta' => json_encode(['username' => $username, 'username_exists' => $exists, 'reason' => $reason]),
        ];
    }

    /**
     * @param  Person  $person
     */
    private function closedSession(int $installId, array $person, string $ip, string $ua, Carbon $login, Carbon $end): void
    {
        if ($end->isFuture()) {
            return;
        }

        $parsed = $this->uas->parse($ua);
        Session::create([
            'install_id' => $installId,
            'account_id' => $this->accounts[$installId.':'.$person['wp_ids'][$installId]],
            'token_hash' => hash('sha256', Str::random(40)),
            'user_login' => $person['login'],
            'ip' => $ip,
            'ip_hash' => $this->ips->hash($ip),
            'ip_class' => $this->ips->classify($ip),
            ...$this->geo($ip),
            'user_agent' => $ua,
            'ua_family' => $parsed['family'],
            'ua_os' => $parsed['os'],
            'login_at' => $login->copy()->utc(),
            'expires_at' => $login->copy()->utc()->addDays(2),
            'first_seen_at' => $login->copy()->utc()->addMinutes(2),
            'last_seen_at' => $end->copy()->utc()->subMinutes(3),
            'last_census_at' => $end->copy()->utc(),
            'ended_at' => $end->copy()->utc(),
            'end_reason' => mt_rand(0, 2) ? 'logout' : 'expired',
        ]);
    }

    private function openSessions(): void
    {
        // Sessions open right now. Two thirds of them active in the last few minutes.
        $n = 0;
        foreach ($this->people as $person) {
            foreach ($person['installs'] as $installId) {
                if (mt_rand(1, 100) > 45 && empty($person['shared'])) {
                    continue;
                }

                $n++;
                $loginAt = now()->subMinutes(mt_rand(20, 600));
                $lastSeen = $n % 3 === 0 ? now()->subMinutes(mt_rand(20, 120)) : now()->subSeconds(mt_rand(20, 280));
                $ip = $n % 5 === 0 ? $person['home_ip'] : $person['office_ip'];
                $ua = $person['ua'];
                $parsed = $this->uas->parse($ua);
                $hash = hash('sha256', Str::random(40));
                $wpId = $person['wp_ids'][$installId];

                $this->event($installId, 1, 'login.success', $loginAt->copy()->setTimezone(self::TZ), $person, $ip, $ua, meta: ['session' => $hash]);

                Session::create([
                    'install_id' => $installId,
                    'account_id' => $this->accounts[$installId.':'.$wpId],
                    'token_hash' => $hash,
                    'user_login' => $person['login'],
                    'ip' => $ip,
                    'ip_hash' => $this->ips->hash($ip),
                    'ip_class' => $this->ips->classify($ip),
                    ...$this->geo($ip),
                    'user_agent' => $ua,
                    'ua_family' => $parsed['family'],
                    'ua_os' => $parsed['os'],
                    'login_at' => $loginAt,
                    'expires_at' => $loginAt->copy()->addDays(2),
                    'first_seen_at' => $loginAt->copy()->addMinutes(2),
                    'last_seen_at' => $lastSeen,
                    'last_census_at' => now()->subMinutes(2),
                ]);

                DB::table('accounts')->where('id', $this->accounts[$installId.':'.$wpId])->update(['last_seen_at' => $lastSeen, 'last_login_at' => $loginAt]);
            }
        }

        // The shared account has a second session open at the same time from a residential IP.
        $shared = $this->people['webteam'];
        $installId = $shared['installs'][0];
        Session::create([
            'install_id' => $installId, 'account_id' => $this->accounts[$installId.':900'],
            'token_hash' => hash('sha256', Str::random(40)), 'user_login' => 'webteam',
            'ip' => '198.51.100.77', 'ip_hash' => $this->ips->hash('198.51.100.77'), 'ip_class' => $this->ips->classify('198.51.100.77'), ...$this->geo('198.51.100.77'),
            'user_agent' => self::BROWSERS[3], 'ua_family' => 'Firefox', 'ua_os' => 'macOS',
            'login_at' => now()->subMinutes(50), 'expires_at' => now()->addDays(2), 'first_seen_at' => now()->subMinutes(48),
            'last_seen_at' => now()->subMinutes(1), 'last_census_at' => now()->subMinutes(2),
        ]);

        $this->flush();
    }

    private function activitySamples(): void
    {
        $rows = [];
        foreach ($this->estate as $installId => $entry) {
            $size = count($entry['sites']) + 2;
            for ($t = now()->subHours(26)->startOfHour(); $t->lte(now()); $t->addMinutes(5)) {
                $local = $t->copy()->setTimezone(self::TZ);
                $workday = ! $local->isWeekend() && $local->hour >= 7 && $local->hour < 18;
                $base = $workday ? $size * (0.6 + 0.4 * sin(($local->hour - 7) / 11 * M_PI)) : ($local->hour >= 19 && $local->hour <= 22 ? 1 : 0);
                $active = max(0, (int) round($base + mt_rand(-1, 1)));
                $rows[] = [
                    'install_id' => $installId,
                    'sampled_at' => $t->copy()->utc(),
                    'open_sessions' => $active + mt_rand(2, 6),
                    'active_5m' => $active,
                ];
            }
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            ActivitySample::insert($chunk);
        }
    }

    private function health(): void
    {
        $i = 0;
        foreach ($this->estate as $installId => $entry) {
            $install = $entry['install'];
            $silent = $i === 3;
            $lastPing = $silent ? now()->subMinutes(47) : now()->subSeconds(mt_rand(20, 240));
            $install->forceFill([
                'last_ping_at' => $lastPing,
                'queue_depth' => $silent ? 1843 : ($i === 4 ? 340 : mt_rand(0, 12)),
                'oldest_queued_at' => $silent ? now()->subMinutes(52) : now()->subSeconds(mt_rand(10, 60)),
                'last_ship_at' => $silent ? now()->subMinutes(52) : now()->subSeconds(mt_rand(10, 70)),
                'clock_skew_seconds' => $i === 2 ? 41.2 : round(mt_rand(-150, 150) / 100, 3),
                'last_error' => $silent ? 'cURL error 28: Operation timed out after 15001 milliseconds' : null,
            ])->save();

            for ($t = $lastPing->copy()->subHours(2); $t->lte($lastPing); $t->addMinutes(5)) {
                HealthPing::create([
                    'install_id' => $installId, 'received_at' => $t->copy(), 'agent_version' => $install->agent_version,
                    'queue_depth' => $install->queue_depth, 'clock_skew_seconds' => $install->clock_skew_seconds,
                ]);
            }

            $i++;
        }
    }

    /**
     * Insert buffered event rows, one synthetic batch per install per UTC day, so every event
     * references a batch as it would from a real agent.
     */
    private function flush(): void
    {
        $groups = [];
        foreach ($this->rows as $row) {
            $groups[$row['install_id'].'|'.substr($row['occurred_at'], 0, 10)][] = $row;
        }

        ksort($groups);

        foreach ($groups as $key => $rows) {
            [$installId] = explode('|', $key);
            $installId = (int) $installId;
            $body = json_encode($rows);
            $receivedTimes = array_column($rows, 'received_at');
            $received = max($receivedTimes);
            $batch = Batch::create([
                'install_id' => $installId,
                'stream' => 'seed',
                'sequence' => ++$this->estate[$installId]['seq'],
                'body_hash' => hash('sha256', (string) $body),
                'signature' => hash('sha256', 'demo-seed'.$key),
                'item_count' => count($rows),
                'received_at' => Carbon::parse($received),
                'agent_version' => '0.1.0',
                'status' => 'processed',
                'processed_at' => Carbon::parse($received),
            ]);
            usort($rows, fn (array $a, array $b): int => strcmp($a['occurred_at'], $b['occurred_at']));
            // Hashed like a real batch, so rollcall:verify-integrity reports the demo estate as ok.
            $rows = array_map(fn ($r, $position): array => EventDigest::seal($r + ['batch_id' => $batch->id, 'batch_position' => $position]), $rows, array_keys($rows));
            foreach (array_chunk($rows, 300) as $chunk) {
                DB::table('events')->insert($chunk);
            }

            $index = EventDigest::index($batch->id);
            $batch->forceFill(['row_index' => $index, 'events_digest' => EventDigest::batchDigest($index), 'event_count' => count($index)])->save();
        }

        $this->rows = [];
    }
}
