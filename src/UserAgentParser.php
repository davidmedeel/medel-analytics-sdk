<?php

declare(strict_types=1);

namespace Medel\Analytics;

/**
 * Compact User-Agent and country extractor.
 * Stores normalized short tokens (e.g., Chrome / Windows / desktop) to keep SQLite small.
 */
final class UserAgentParser
{
    /**
     * @return array{browser: string, os: string, device_type: string}
     */
    public static function parse(string $userAgent): array
    {
        $ua = $userAgent;
        $lower = strtolower($ua);

        // Device type
        $device = 'desktop';
        if (preg_match('/ipad|tablet|playbook|silk|(android(?!.*mobi))/i', $ua)) {
            $device = 'tablet';
        } elseif (preg_match('/mobile|iphone|ipod|android.*mobi|blackberry|iemobile|opera mini/i', $ua)) {
            $device = 'mobile';
        }

        // OS
        $os = 'Other';
        if (str_contains($lower, 'iphone') || str_contains($lower, 'ipad') || str_contains($lower, 'ipod')) {
            $os = 'iOS';
        } elseif (str_contains($lower, 'android')) {
            $os = 'Android';
        } elseif (str_contains($lower, 'windows')) {
            $os = 'Windows';
        } elseif (str_contains($lower, 'mac os x') || str_contains($lower, 'macintosh')) {
            $os = 'macOS';
        } elseif (str_contains($lower, 'cros')) {
            $os = 'ChromeOS';
        } elseif (str_contains($lower, 'linux')) {
            $os = 'Linux';
        }

        // Browser (order matters because Chrome/Safari tokens appear inside Edge/Opera/Brave)
        $browser = 'Other';
        if (str_contains($lower, 'edg/') || str_contains($lower, 'edge/')) {
            $browser = 'Edge';
        } elseif (str_contains($lower, 'opr/') || str_contains($lower, 'opera')) {
            $browser = 'Opera';
        } elseif (str_contains($lower, 'samsungbrowser')) {
            $browser = 'Samsung Internet';
        } elseif (str_contains($lower, 'firefox') || str_contains($lower, 'fxios')) {
            $browser = 'Firefox';
        } elseif (str_contains($lower, 'brave')) {
            $browser = 'Brave';
        } elseif (str_contains($lower, 'chrome') || str_contains($lower, 'crios')) {
            $browser = 'Chrome';
        } elseif (str_contains($lower, 'safari')) {
            $browser = 'Safari';
        }

        return [
            'browser' => $browser,
            'os' => $os,
            'device_type' => $device,
        ];
    }

    /**
     * Resolves an ISO 3166-1 alpha-2 country code from CDN/proxy headers or Accept-Language fallback.
     */
    public static function resolveCountry(array $server): string
    {
        foreach (['HTTP_CF_IPCOUNTRY', 'HTTP_X_COUNTRY_CODE', 'HTTP_X_APPENGINE_COUNTRY', 'GEOIP_COUNTRY_CODE'] as $hdr) {
            $val = strtoupper(trim((string)($server[$hdr] ?? '')));
            if (preg_match('/^[A-Z]{2}$/', $val) && !in_array($val, ['XX', 'T1'], true)) {
                return $val;
            }
        }

        $lang = (string)($server['HTTP_ACCEPT_LANGUAGE'] ?? '');
        if (preg_match('/^[a-z]{2}-([A-Z]{2})/i', trim($lang), $m)) {
            return strtoupper($m[1]);
        }

        return 'UN';
    }
}
