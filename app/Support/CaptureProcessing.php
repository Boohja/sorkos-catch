<?php

declare(strict_types=1);

namespace Catch\Support;

final class CaptureProcessing
{
    public const PREVIEW = 'link_preview_fetch';
    public const CAPTIONS = 'tiktok_captions_fetch';

    public static function isTikTokVideo(string $url): bool
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $path = (string) parse_url($url, PHP_URL_PATH);

        return match ($host) {
            'vm.tiktok.com', 'vt.tiktok.com' => preg_match('~^/[a-z0-9]+/?$~iD', $path) === 1,
            'tiktok.com', 'www.tiktok.com', 'm.tiktok.com' => preg_match('~^/(?:@[^/]+/video/\d+|t/[a-z0-9]+)/?$~iD', $path) === 1,
            default => false,
        };
    }

    public static function nextAt(string $url, array $metadata): ?int
    {
        if (!preg_match('~^https?://~i', $url)) {
            return null;
        }

        $next = self::stageAt($metadata[self::PREVIEW] ?? null);
        if (!self::isTikTokVideo($url)) {
            return $next;
        }

        $captions = self::stageAt($metadata[self::CAPTIONS] ?? null);
        return $next === null ? $captions : ($captions === null ? $next : min($next, $captions));
    }

    public static function stageAt(mixed $state): ?int
    {
        if (!is_array($state)) {
            return 0;
        }
        if (in_array($state['status'] ?? '', ['complete', 'unavailable'], true) || (int) ($state['attempts'] ?? 0) >= 3) {
            return null;
        }

        return strtotime((string) ($state['retry_at'] ?? '')) ?: 0;
    }
}
