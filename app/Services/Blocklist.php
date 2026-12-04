<?php

namespace App\Services;

use App\Models\BlockedAddress;
use App\Models\DashboardAudit;
use App\Models\Install;
use App\Models\KnownNetwork;
use App\Models\User;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * The failed-login block list: the one enforcement in v1 (SPEC section 6). Operators add addresses;
 * agents receive the list in health responses and refuse login attempts from them.
 *
 * Guardrails: single addresses or ranges no wider than /24 (IPv4) or /64 (IPv6); never private,
 * loopback, or link-local addresses, nor a range that takes one in; never inside a known network marked uams, va, or ach (shared
 * office addresses, where one block would lock out a whole building); every entry expires. An
 * IPv4-mapped IPv6 address, in an entry or in a known network, is judged as the IPv4 one it names,
 * and an entry is stored that way, because agents recognize only some spellings of the mapped form.
 */
class Blocklist
{
    /** @var list<int> */
    public const DURATIONS = [1, 7, 30];

    /**
     * Returns an error message, or null when the address may be blocked.
     */
    public function refusal(string $cidr): ?string
    {
        $cidr = trim($cidr);
        if (preg_match('#^([0-9a-fA-F:.]+)(?:/(\d{1,3}))?$#', $cidr, $m) !== 1 || filter_var($m[1], FILTER_VALIDATE_IP) === false) {
            return 'Enter one address like 203.0.113.7, or a range like 203.0.113.0/24.';
        }

        $ip = $m[1];
        $v6 = str_contains($ip, ':');
        $max = $v6 ? 128 : 32;
        // The digits compare as a number either way; the cast says so.
        // @pest-mutate-ignore: RemoveIntegerCast
        $bits = isset($m[2]) ? (int) $m[2] : $max;

        $mapped = $this->mappedIpv4($ip);
        if ($mapped !== null && $bits <= $max) {
            // The first 96 bits only say that the rest is an IPv4 address.
            [$ip, $v6, $max, $bits] = [$mapped, false, 32, $bits - 96];
            $cidr = isset($m[2]) ? $ip.'/'.$bits : $ip;
        }

        if ($bits > $max || $bits < ($v6 ? 64 : 24)) {
            return $v6 ? 'IPv6 ranges can be no wider than /64.' : 'IPv4 ranges can be no wider than /24.';
        }

        $reserved = ['127.0.0.0/8', '::1/128', '169.254.0.0/16', 'fe80::/10', '0.0.0.0/8', '::/128'];
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE) === false || IpUtils::checkIp($ip, $reserved)
            || array_any($reserved, fn (string $range): bool => $this->contains($cidr, $range))) {
            return 'Private, loopback, and link-local addresses cannot be blocked.';
        }

        foreach (KnownNetwork::query()->whereIn('ip_class', ['uams', 'va', 'ach'])->get() as $network) {
            $range = $this->asIpv4($network->cidr);
            if (IpUtils::checkIp($ip, $range) || $this->contains($cidr, $range)) {
                return "That address is in the known network \"{$network->label}\" ({$network->ip_class}). Blocking it could lock out a whole office.";
            }
        }

        return null;
    }

    public function add(string $cidr, int $days, string $reason, User $by, ?int $installId = null): BlockedAddress
    {
        $days = in_array($days, self::DURATIONS, true) ? $days : 7;
        $entry = BlockedAddress::create([
            'cidr' => $this->asIpv4(trim($cidr)),
            'install_id' => $installId,
            'reason' => mb_substr(trim($reason) ?: 'Added from the dashboard', 0, 1000),
            'created_by' => $by->id,
            'created_at' => now(),
            'expires_at' => now()->addDays($days),
        ]);
        DashboardAudit::record('block_add', 'blocked:'.$entry->id, ['cidr' => $entry->cidr, 'days' => $days, 'install' => $installId]);

        return $entry;
    }

    public function remove(BlockedAddress $entry, User $by): void
    {
        $entry->forceFill(['removed_at' => now(), 'removed_by' => $by->id])->save();
        DashboardAudit::record('block_remove', 'blocked:'.$entry->id, ['cidr' => $entry->cidr]);
    }

    /**
     * What one install receives: active entries for it or for every install, plus a version hash
     * so the agent rewrites its copy only when something changed.
     *
     * @return array{version: string, entries: list<array{cidr: string, expires_at: string}>}
     */
    public function forInstall(Install $install): array
    {
        // get() already gives a list; array_values says so for the type.
        // @pest-mutate-ignore: UnwrapArrayValues
        $entries = array_values(BlockedAddress::query()->active()
            ->where(fn ($q) => $q->whereNull('install_id')->orWhere('install_id', $install->id))
            ->orderBy('id')
            ->limit(1000)
            ->get()
            ->map(fn (BlockedAddress $b): array => ['cidr' => $b->cidr, 'expires_at' => $b->expires_at->utc()->format('Y-m-d\TH:i:s\Z')])
            ->all());

        // json_encode cannot fail on these strings; the cast is for the type.
        // @pest-mutate-ignore: RemoveStringCast
        return ['version' => hash('sha256', (string) json_encode($entries)), 'entries' => $entries];
    }

    /**
     * The IPv4 address an IPv4-mapped IPv6 address (::ffff:a.b.c.d) stands for, or null for any other.
     */
    private function mappedIpv4(string $ip): ?string
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
            return null;
        }

        $packed = (string) inet_pton($ip);

        // Ten zero bytes and two of ones mark a mapped address.
        return str_starts_with(bin2hex($packed), str_repeat('0', 20).'ffff') ? (string) inet_ntop(substr($packed, 12)) : null;
    }

    /**
     * A range written in IPv4-mapped form as the IPv4 range it covers; any other as it is.
     */
    private function asIpv4(string $range): string
    {
        [$ip, $bits] = array_pad(explode('/', $range, 2), 2, null);
        $mapped = $this->mappedIpv4((string) $ip);

        if ($mapped === null || ($bits !== null && (int) $bits < 96)) {
            return $range;
        }

        return $bits === null ? $mapped : $mapped.'/'.((int) $bits - 96);
    }

    /**
     * Whether a candidate range would swallow a whole known network (for example 192.0.2.0/24 over an office /25).
     */
    private function contains(string $candidate, string $network): bool
    {
        if (! str_contains($candidate, '/')) {
            return false;
        }

        [$netIp] = explode('/', $network);

        return IpUtils::checkIp($netIp, $candidate);
    }
}
