<?php

declare(strict_types=1);

namespace Medel\Analytics;

/**
 * Immutable SDK configuration object.
 */
final class Config
{
    public const MODE_PRIVACY_FIRST = 'privacy_first';
    public const MODE_COOKIE = 'cookie';

    public readonly string $dbPath;
    public readonly string $secretSalt;
    public readonly string $siteHost;
    public readonly string $timezone;
    public readonly int $retentionDays;
    public readonly int $sessionTtlMinutes;
    public readonly string $trackingMode;
    public readonly int $cookieTtlDays;
    public readonly int $dedupeSeconds;
    public readonly int $autoRollupProbability;
    public readonly bool $respectDnt;
    public readonly bool $ignoreBots;
    /** @var string[] */
    public readonly array $excludedIps;
    /** @var string[] */
    public readonly array $excludedPathPrefixes;

    public function __construct(array $options = [])
    {
        $this->dbPath = (string)($options['db_path'] ?? sys_get_temp_dir() . '/medel_analytics.sqlite');
        $this->secretSalt = (string)($options['secret_salt'] ?? 'change-this-default-secret-salt');
        $this->siteHost = strtolower((string)($options['site_host'] ?? ($_SERVER['HTTP_HOST'] ?? 'localhost')));
        $this->timezone = (string)($options['timezone'] ?? 'UTC');
        $this->retentionDays = max(1, (int)($options['retention_days'] ?? 90));
        $this->sessionTtlMinutes = max(5, (int)($options['session_ttl_minutes'] ?? 30));

        $mode = (string)($options['tracking_mode'] ?? self::MODE_PRIVACY_FIRST);
        $this->trackingMode = in_array($mode, [self::MODE_PRIVACY_FIRST, self::MODE_COOKIE], true)
            ? $mode
            : self::MODE_PRIVACY_FIRST;

        $this->cookieTtlDays = max(1, min(730, (int)($options['cookie_ttl_days'] ?? 90)));
        $this->dedupeSeconds = max(0, (int)($options['dedupe_seconds'] ?? 2));
        $this->autoRollupProbability = max(0, min(100, (int)($options['auto_rollup_probability'] ?? 2)));
        $this->respectDnt = (bool)($options['respect_dnt'] ?? false);
        $this->ignoreBots = (bool)($options['ignore_bots'] ?? true);
        $this->excludedIps = array_values(array_filter(array_map('strval', $options['excluded_ips'] ?? [])));
        $this->excludedPathPrefixes = array_values(array_filter(array_map('strval', $options['excluded_path_prefixes'] ?? ['/admin', '/api'])));
    }
}
