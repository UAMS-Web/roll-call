<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Coarse browser family and OS, enough for "different UA family" comparisons. Not a full parser.
 */
class UserAgentParser
{
    /**
     * @return array{family: string|null, os: string|null}
     */
    public function parse(?string $ua): array
    {
        if ($ua === null || trim($ua) === '') {
            return ['family' => null, 'os' => null];
        }

        return ['family' => $this->family($ua), 'os' => $this->os($ua)];
    }

    private function family(string $ua): string
    {
        $rules = [
            '/WordPress\//i' => 'WordPress',
            '/WP[- ]CLI/i' => 'WP-CLI',
            '/curl\//i' => 'curl',
            '/python-requests|python-urllib/i' => 'Python',
            '/Edg(e|A|iOS)?\//' => 'Edge',
            '/OPR\/|Opera/' => 'Opera',
            '/Firefox\/|FxiOS\//' => 'Firefox',
            '/Chrome\/|CriOS\//' => 'Chrome',
            '/Safari\//' => 'Safari',
            '/bot|crawler|spider/i' => 'Bot',
        ];

        foreach ($rules as $pattern => $name) {
            if (preg_match($pattern, $ua) === 1) {
                return $name;
            }
        }

        return 'Other';
    }

    private function os(string $ua): ?string
    {
        $rules = [
            '/iPhone|iPad|iPod/' => 'iOS',
            '/Android/' => 'Android',
            '/Windows NT/' => 'Windows',
            '/Mac OS X|Macintosh/' => 'macOS',
            '/CrOS/' => 'ChromeOS',
            '/Linux/' => 'Linux',
        ];

        foreach ($rules as $pattern => $name) {
            if (preg_match($pattern, $ua) === 1) {
                return $name;
            }
        }

        return null;
    }
}
