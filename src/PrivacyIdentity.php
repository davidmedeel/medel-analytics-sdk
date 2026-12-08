<?php

declare(strict_types=1);

namespace Medel\Analytics;

/**
 * Generates privacy-first, non-repeating daily visitor hashes (zero cookies)
 * or optional first-party cookie tokens for multi-day retention when consent is obtained.
 */
final class PrivacyIdentity
{
    public const COOKIE_NAME = '_medel_vid';

    /**
     * Resolves visitor hash plus whether a new cookie token was issued (in MODE_COOKIE).
     *
     * @return array{visitor_hash: string, issued_cookie_token: ?string}
     */
    public static function resolveVisitorIdentity(Config $config, string $ip, string $userAgent, string $dayYmd, string $dailySalt, array $cookies = []): array
    {
        if ($config->trackingMode === Config::MODE_COOKIE) {
            $token = trim((string)($cookies[self::COOKIE_NAME] ?? ''));
            $issuedToken = null;
            if ($token === '' || !preg_match('/^[a-f0-9]{32,64}$/i', $token)) {
                $token = bin2hex(random_bytes(16));
                $issuedToken = $token;
            }
            return [
                'visitor_hash' => hash_hmac('sha256', 'cookie:' . $token, $config->secretSalt),
                'issued_cookie_token' => $issuedToken,
            ];
        }

        // Privacy-first daily rotating HMAC: zero cookies, zero stored PII
        $fingerprint = implode('|', [
            trim($ip),
            trim($userAgent),
            $config->siteHost,
            $dayYmd,
            $dailySalt,
        ]);

        return [
            'visitor_hash' => hash_hmac('sha256', $fingerprint, $config->secretSalt),
            'issued_cookie_token' => null,
        ];
    }

    public static function resolveVisitorHash(Config $config, string $ip, string $userAgent, string $dayYmd, string $dailySalt, array $cookies = []): string
    {
        return self::resolveVisitorIdentity($config, $ip, $userAgent, $dayYmd, $dailySalt, $cookies)['visitor_hash'];
    }

    /**
     * Resolves real client IP respecting standard reverse-proxy / Cloudflare headers.
     */
    public static function resolveClientIp(array $server): string
    {
        foreach (['HTTP_CF_CONNECTING_IP', 'HTTP_X_FORWARDED_FOR', 'HTTP_X_REAL_IP', 'REMOTE_ADDR'] as $key) {
            $raw = trim((string)($server[$key] ?? ''));
            if ($raw === '') {
                continue;
            }
            if (str_contains($raw, ',')) {
                $parts = explode(',', $raw);
                $raw = trim($parts[0]);
            }
            if (filter_var($raw, FILTER_VALIDATE_IP)) {
                return $raw;
            }
        }

        return '0.0.0.0';
    }
}
