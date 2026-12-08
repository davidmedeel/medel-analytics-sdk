<?php

declare(strict_types=1);

namespace Medel\Analytics;

/**
 * Classifies automated bots, scrapers, search crawlers, and AI crawlers
 * so human analytics metrics stay accurate.
 */
final class BotDetector
{
    private const BOT_SIGNATURES = [
        'bot', 'crawl', 'spider', 'slurp', 'mediapartners', 'adsbot',
        'googlebot', 'bingbot', 'yandex', 'baiduspider', 'duckduckbot',
        'gptbot', 'oai-searchbot', 'chatgpt-user', 'claudebot', 'anthropic-ai',
        'perplexitybot', 'google-extended', 'ccbot', 'bytespider', 'meta-externalagent',
        'facebookexternalhit', 'twitterbot', 'pinterestbot', 'linkedinbot',
        'whatsapp', 'telegrambot', 'discordbot', 'slackbot', 'applebot',
        'semrush', 'ahrefs', 'mj12bot', 'dotbot', 'screaming frog',
        'headlesschrome', 'phantomjs', 'puppeteer', 'playwright', 'selenium',
        'curl/', 'wget/', 'python-requests', 'httpx', 'aiohttp', 'guzzle',
        'postman', 'insomnia', 'uptime', 'pingdom', 'statuscake', 'monitoring'
    ];

    public static function isBot(string $userAgent): bool
    {
        $ua = trim($userAgent);
        if ($ua === '') {
            return true;
        }

        $lower = strtolower($ua);
        foreach (self::BOT_SIGNATURES as $sig) {
            if (str_contains($lower, $sig)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Identifies AI crawlers specifically when callers want crawler telemetry.
     */
    public static function detectAiCrawler(string $userAgent): ?string
    {
        $lower = strtolower($userAgent);
        $aiCrawlers = [
            'oai-searchbot' => 'OpenAI SearchBot',
            'chatgpt-user' => 'ChatGPT User',
            'gptbot' => 'GPTBot',
            'perplexitybot' => 'PerplexityBot',
            'claudebot' => 'ClaudeBot',
            'google-extended' => 'Google-Extended',
            'applebot-extended' => 'Applebot-Extended',
        ];

        foreach ($aiCrawlers as $needle => $label) {
            if (str_contains($lower, $needle)) {
                return $label;
            }
        }

        return null;
    }
}
