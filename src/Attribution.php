<?php

declare(strict_types=1);

namespace Medel\Analytics;

/**
 * Classifies traffic sources, UTM campaigns, and AI referrals (ChatGPT, Perplexity, Claude, Gemini, etc.).
 */
final class Attribution
{
    private const AI_DOMAINS = [
        'chatgpt.com' => 'ChatGPT',
        'chat.openai.com' => 'ChatGPT',
        'perplexity.ai' => 'Perplexity',
        'claude.ai' => 'Claude',
        'gemini.google.com' => 'Gemini',
        'bard.google.com' => 'Gemini',
        'copilot.microsoft.com' => 'Copilot',
        'you.com' => 'You.com',
        'phind.com' => 'Phind',
        'grok.com' => 'Grok',
        'meta.ai' => 'Meta AI',
        'kagi.com' => 'Kagi',
        'deepseek.com' => 'DeepSeek',
    ];

    private const SEARCH_DOMAINS = [
        'google.' => 'Google',
        'bing.com' => 'Bing',
        'duckduckgo.com' => 'DuckDuckGo',
        'search.yahoo.' => 'Yahoo',
        'yandex.' => 'Yandex',
        'baidu.com' => 'Baidu',
        'ecosia.org' => 'Ecosia',
        'search.brave.com' => 'Brave Search',
        'qwant.com' => 'Qwant',
        'startpage.com' => 'Startpage',
    ];

    private const SOCIAL_DOMAINS = [
        'pinterest.' => 'Pinterest',
        'pin.it' => 'Pinterest',
        'instagram.com' => 'Instagram',
        'l.instagram.com' => 'Instagram',
        'tiktok.com' => 'TikTok',
        'youtube.com' => 'YouTube',
        'youtu.be' => 'YouTube',
        'facebook.com' => 'Facebook',
        'l.facebook.com' => 'Facebook',
        'fb.com' => 'Facebook',
        'twitter.com' => 'X / Twitter',
        't.co' => 'X / Twitter',
        'x.com' => 'X / Twitter',
        'reddit.com' => 'Reddit',
        'linkedin.com' => 'LinkedIn',
        'threads.net' => 'Threads',
        'whatsapp.com' => 'WhatsApp',
    ];

    /**
     * @return array{source: string, channel: string, referrer_domain: string, utm_source: string, utm_medium: string, utm_campaign: string}
     */
    public static function classify(string $url, string $referrer, string $siteHost): array
    {
        $queryStr = (string)(parse_url($url, PHP_URL_QUERY) ?? '');
        $query = [];
        if ($queryStr !== '') {
            parse_str($queryStr, $query);
        }

        $utmSource = trim((string)($query['utm_source'] ?? ''));
        $utmMedium = trim((string)($query['utm_medium'] ?? ''));
        $utmCampaign = trim((string)($query['utm_campaign'] ?? ''));

        $refHost = strtolower((string)(parse_url(trim($referrer), PHP_URL_HOST) ?? ''));
        $refHost = preg_replace('/^www\./', '', $refHost);
        $cleanSiteHost = preg_replace('/^www\./', '', strtolower(trim(explode(':', $siteHost)[0])));

        // Treat internal site navigation as direct/no external referrer
        if ($refHost !== '' && ($refHost === $cleanSiteHost || str_ends_with($refHost, '.' . $cleanSiteHost))) {
            $refHost = '';
        }

        // 1. Check UTM source first (e.g., ChatGPT appends ?utm_source=chatgpt.com)
        if ($utmSource !== '') {
            $utmLower = strtolower($utmSource);
            foreach (self::AI_DOMAINS as $domain => $label) {
                if (str_contains($utmLower, str_replace('.com', '', $domain)) || str_contains($utmLower, $domain)) {
                    return [
                        'source' => $label,
                        'channel' => 'AI Search',
                        'referrer_domain' => $refHost !== '' ? $refHost : $utmLower,
                        'utm_source' => $utmSource,
                        'utm_medium' => $utmMedium,
                        'utm_campaign' => $utmCampaign,
                    ];
                }
            }

            $mediumLower = strtolower($utmMedium);
            $channel = 'Campaign';
            if (in_array($mediumLower, ['cpc', 'ppc', 'paid', 'paid_search', 'sem'], true)) {
                $channel = 'Paid Search';
            } elseif (in_array($mediumLower, ['paid_social', 'paidsocial', 'social_ads'], true)) {
                $channel = 'Paid Social';
            } elseif (in_array($mediumLower, ['email', 'newsletter'], true)) {
                $channel = 'Email';
            } elseif ($mediumLower === 'organic') {
                $channel = 'Organic Search';
            } elseif ($mediumLower === 'social') {
                $channel = 'Organic Social';
            } elseif ($mediumLower === 'ai' || $mediumLower === 'llm') {
                $channel = 'AI Search';
            }

            return [
                'source' => ucfirst($utmSource),
                'channel' => $channel,
                'referrer_domain' => $refHost !== '' ? $refHost : $utmLower,
                'utm_source' => $utmSource,
                'utm_medium' => $utmMedium,
                'utm_campaign' => $utmCampaign,
            ];
        }

        // 2. Match external referrer host against AI engines, search engines, and social platforms
        if ($refHost !== '') {
            foreach (self::AI_DOMAINS as $domain => $label) {
                if ($refHost === $domain || str_ends_with($refHost, '.' . $domain)) {
                    return [
                        'source' => $label,
                        'channel' => 'AI Search',
                        'referrer_domain' => $refHost,
                        'utm_source' => '',
                        'utm_medium' => '',
                        'utm_campaign' => '',
                    ];
                }
            }

            foreach (self::SEARCH_DOMAINS as $needle => $label) {
                if (str_contains($refHost, $needle)) {
                    return [
                        'source' => $label,
                        'channel' => 'Organic Search',
                        'referrer_domain' => $refHost,
                        'utm_source' => '',
                        'utm_medium' => '',
                        'utm_campaign' => '',
                    ];
                }
            }

            foreach (self::SOCIAL_DOMAINS as $needle => $label) {
                if (str_contains($refHost, $needle)) {
                    return [
                        'source' => $label,
                        'channel' => 'Organic Social',
                        'referrer_domain' => $refHost,
                        'utm_source' => '',
                        'utm_medium' => '',
                        'utm_campaign' => '',
                    ];
                }
            }

            return [
                'source' => $refHost,
                'channel' => 'Referral',
                'referrer_domain' => $refHost,
                'utm_source' => '',
                'utm_medium' => '',
                'utm_campaign' => '',
            ];
        }

        return [
            'source' => 'Direct',
            'channel' => 'Direct',
            'referrer_domain' => '',
            'utm_source' => '',
            'utm_medium' => '',
            'utm_campaign' => '',
        ];
    }
}
