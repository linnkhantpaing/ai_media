<?php

namespace App\Support;

/**
 * Video links the Studio can import: YouTube videos/Shorts and Internet Archive (archive.org)
 * public-domain items. Returns one canonical URL, or null when the link is not supported.
 */
final class YouTubeUrl
{
    public static function isArchive(string $url): bool
    {
        return str_starts_with($url, 'https://archive.org/details/');
    }

    /** Video ID (YouTube) or item identifier (archive.org) of a supported link. */
    public static function id(string $input): ?string
    {
        $url = self::normalize($input);

        return $url === null ? null : (self::isArchive($url) ? substr($url, 28) : substr($url, -11));
    }

    public static function normalize(string $input): ?string
    {
        $parts = parse_url(trim($input));
        if (! is_array($parts) || ! in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) {
            return null;
        }
        $host = strtolower($parts['host'] ?? '');
        $path = $parts['path'] ?? '';
        if (in_array($host, ['archive.org', 'www.archive.org'], true)) {
            return preg_match('#^/(?:details|embed)/([A-Za-z0-9][A-Za-z0-9._-]{0,99})(?:/.*)?$#D', $path, $match) ? 'https://archive.org/details/'.$match[1] : null;
        }
        $id = null;
        if (in_array($host, ['youtu.be', 'www.youtu.be'], true)) {
            if (preg_match('#^/([a-zA-Z0-9_-]{11})/?$#D', $path, $match)) {
                $id = $match[1];
            }
        } elseif (in_array($host, ['youtube.com', 'www.youtube.com', 'm.youtube.com', 'music.youtube.com'], true)) {
            if ($path === '/watch' || $path === '/watch/') {
                parse_str($parts['query'] ?? '', $query);
                $id = is_string($query['v'] ?? null) ? $query['v'] : null;
            } elseif (preg_match('#^/(?:shorts|embed|live)/([a-zA-Z0-9_-]{11})/?$#D', $path, $match)) {
                $id = $match[1];
            }
        }
        if (! is_string($id) || ! preg_match('/^[a-zA-Z0-9_-]{11}$/D', $id)) {
            return null;
        }

        return 'https://www.youtube.com/watch?v='.$id;
    }
}
