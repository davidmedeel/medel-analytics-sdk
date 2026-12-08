<?php

declare(strict_types=1);

namespace Medel\Analytics;

/**
 * Generates privacy-first, non-repeating daily visitor and session hashes
 * without requiring cookies or storing raw IP addresses.
 */
final class PrivacyIdentity
{
    public const COOKIE_NAME = '_medel_vid';

    /**
     * Resolves an anonymized visitor hash that stays identical for the same visitor
     * across pageviews on a given day, preventing duplicate unique visitor inflation.
     */
    public static function resolveVisitorHash(Config $config, string $ip, string $userAgent, string $dayYmd, string $dailySalt, array $cookies = []): string
    {
        if ($config->trackingMode === Config::MODE_COOKIE) {
            $token = trim((string)($cookies[self::COOKIE_NAME] ?? ''));
            if ($token !== '' && preg_match('/^[a-f0-9]{32,64}$/i', $token)) {
                return hash_hmac('sha256', 'cookie:' . $token, $config->secretSalt);
            }
        }

        // Privacy-first daily rotating HMAC: zero cookies, zero stored PII
        $fingerprint = implode('|', [
            trim($ip),
            trim($userAgent),
            $config->siteHost,
            $dayYmd,
            $dailySalt,
        ]);

        return hash_hmac('sha256', $fingerprint, $config->secretSalt);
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
