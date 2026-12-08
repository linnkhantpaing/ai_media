<?php

namespace App\Services;

use Illuminate\Support\Carbon;

/**
 * Read-only view of the server's log files for the admin Error Logs page, so problems can be
 * traced without SSH. Only Laravel's own logs (storage/logs) and files the server owner lists in
 * ADMIN_EXTRA_LOGS can be read; nothing is ever written or deleted. Keys, tokens and passwords
 * are masked before anything leaves the server.
 */
class ErrorLogs
{
    public const LEVELS = ['emergency', 'alert', 'critical', 'error', 'warning', 'notice', 'info', 'debug'];

    public const PER_PAGE = 40;

    private const SERIOUS = ['emergency', 'alert', 'critical', 'error'];

    /** Readable log files, newest first. */
    public function sources(): array
    {
        $files = glob(storage_path('logs').DIRECTORY_SEPARATOR.'*.log') ?: [];
        foreach ((array) config('operations.extra_logs', []) as $path) {
            $path = trim((string) $path);
            if ($path !== '') {
                $files[] = $path;
            }
        }
        $sources = [];
        foreach (array_unique($files) as $file) {
            $real = realpath($file);
            if ($real === false || ! is_file($real)) {
                continue;
            }
            $sources[self::key($real)] = [
                'key' => self::key($real),
                'name' => basename($real),
                'path' => str_starts_with($real, realpath(storage_path('logs')) ?: "\0") ? 'storage/logs/'.basename($real) : $real,
                'laravel' => str_starts_with($real, realpath(storage_path('logs')) ?: "\0"),
                'readable' => is_readable($real),
                'bytes' => (int) filesize($real),
                'modified' => Carbon::createFromTimestamp((int) filemtime($real))->toIso8601String(),
                'file' => $real,
            ];
        }
        uasort($sources, fn (array $a, array $b): int => [$b['laravel'], $b['modified']] <=> [$a['laravel'], $a['modified']]);

        return $sources;
    }

    /**
     * One page of entries from a source, newest first, with a summary of the scanned part.
     *
     * @param  string  $level  all | errors | warnings | info
     */
    public function read(?string $source, string $level, string $search, int $page): array
    {
        $sources = $this->sources();
        $chosen = $source !== null && isset($sources[$source]) ? $sources[$source] : (reset($sources) ?: null);
        $public = array_values(array_map(fn (array $item): array => array_diff_key($item, ['file' => true]), $sources));
        if ($chosen === null || ! $chosen['readable']) {
            return ['sources' => $public, 'source' => $chosen ? array_diff_key($chosen, ['file' => true]) : null, 'entries' => [], 'summary' => $this->summary([]),
                'pagination' => ['page' => 1, 'pages' => 1, 'total' => 0], 'scanned_bytes' => 0, 'truncated' => false];
        }
        [$text, $truncated] = $this->tail($chosen['file']);
        $entries = $chosen['laravel'] ? $this->laravelEntries($text) : $this->plainEntries($text);
        $entries = array_reverse($entries);
        $summary = $this->summary($entries);
        $needle = mb_strtolower(trim($search));
        $filtered = array_values(array_filter($entries, function (array $entry) use ($level, $needle): bool {
            $matches = match ($level) {
                'errors' => in_array($entry['level'], self::SERIOUS, true),
                'warnings' => $entry['level'] === 'warning',
                'info' => in_array($entry['level'], ['notice', 'info', 'debug'], true),
                default => true,
            };

            return $matches && ($needle === '' || str_contains(mb_strtolower($entry['raw']), $needle));
        }));
        $pages = max(1, (int) ceil(count($filtered) / self::PER_PAGE));
        $page = max(1, min($page, $pages));
        $items = array_map(fn (array $entry): array => $this->present($entry), array_slice($filtered, ($page - 1) * self::PER_PAGE, self::PER_PAGE));

        return ['sources' => $public, 'source' => array_diff_key($chosen, ['file' => true]), 'entries' => $items, 'summary' => $summary,
            'pagination' => ['page' => $page, 'pages' => $pages, 'total' => count($filtered)], 'scanned_bytes' => strlen($text), 'truncated' => $truncated];
    }

    /** Hides keys, tokens and passwords that a log line may carry. */
    public static function redact(string $text): string
    {
        $patterns = [
            '/AIza[0-9A-Za-z_\-]{20,}/' => 'AIza••••',
            '/\b(sk|rk|pk)-[A-Za-z0-9_\-]{16,}/' => '$1-••••',
            '/\bAKIA[0-9A-Z]{12,}/' => 'AKIA••••',
            '/(Bearer|Basic)\s+[A-Za-z0-9._~+\/=\-]{8,}/i' => '$1 ••••',
            '/((?:^|[?&\s])(?:key|api_key|apikey|token|access_token|signature|X-Amz-Signature|X-Amz-Credential|sig)=)[^&\s"\']+/i' => '$1••••',
            '/("(?:[A-Za-z_]*(?:password|passwd|secret|token|api_key|apikey|authorization|cookie|credential)[A-Za-z_]*)"\s*:\s*)"(?:[^"\\\\]|\\\\.)*"/i' => '$1"••••"',
            '/\b((?:password|passwd|secret|api_key|apikey|token)\s*[=:]\s*)[^\s,;"\'}]+/i' => '$1••••',
            '/(x-goog-api-key\s*[:=]\s*)\S+/i' => '$1••••',
        ];

        return (string) preg_replace(array_keys($patterns), array_values($patterns), $text);
    }

    public static function key(string $path): string
    {
        return substr(hash('sha256', $path), 0, 16);
    }

    /** The last part of a file (most recent lines), never more than the configured size. */
    private function tail(string $file): array
    {
        $limit = max(65536, (int) config('operations.log_scan_bytes', 6 * 1024 * 1024));
        $size = (int) filesize($file);
        $handle = fopen($file, 'rb');
        if ($handle === false) {
            return ['', false];
        }
        try {
            $start = max(0, $size - $limit);
            fseek($handle, $start);
            $text = (string) stream_get_contents($handle);
        } finally {
            fclose($handle);
        }
        if ($start > 0 && ($newline = strpos($text, "\n")) !== false) {
            $text = substr($text, $newline + 1);
        }

        return [$text, $start > 0];
    }

    /** Laravel (Monolog) lines: "[2026-12-08 14:13:00] production.ERROR: message {context} [extra]", traces on the lines below. */
    private function laravelEntries(string $text): array
    {
        $entries = [];
        $current = null;
        foreach (preg_split('/\r?\n/', $text) as $line) {
            if (preg_match('/^\[(\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:[+\-]\d{2}:?\d{2}|Z)?)\]\s+([\w\-]+)\.([A-Z]+):\s?(.*)$/', $line, $match)) {
                if ($current) {
                    $entries[] = $current;
                }
                $current = ['time' => $match[1], 'channel' => $match[2], 'level' => strtolower($match[3]), 'raw' => $match[4]];
            } elseif ($current) {
                $current['raw'] .= "\n".$line;
            }
        }
        if ($current) {
            $entries[] = $current;
        }

        return array_map(fn (array $entry): array => $this->splitLaravel($entry), $entries);
    }

    /** Other logs (worker, Supervisor, web server): one entry per line, indented lines join the line above. */
    private function plainEntries(string $text): array
    {
        $entries = [];
        $current = null;
        foreach (preg_split('/\r?\n/', $text) as $line) {
            if (trim($line) === '') {
                continue;
            }
            if ($current && preg_match('/^(\s|#\d|Stack trace|Next |\})/', $line)) {
                $current['raw'] .= "\n".$line;
                $current['trace'] = ltrim(($current['trace'] ?? '')."\n".$line, "\n");

                continue;
            }
            if ($current) {
                $entries[] = $current;
            }
            $time = preg_match('/^\[?(\d{4}[-\/]\d{2}[-\/]\d{2}[ T]\d{2}:\d{2}:\d{2})/', $line, $match) ? str_replace('/', '-', $match[1]) : null;
            $level = match (true) {
                (bool) preg_match('/\b(emerg|emergency|alert|crit|critical|fatal|panic)\b/i', $line) => 'critical',
                (bool) preg_match('/\b(error|exception|failed|failure|exited|killed|segfault|traceback)\b/i', $line) => 'error',
                (bool) preg_match('/\b(warn|warning|deprecated|timeout|timed out)\b/i', $line) => 'warning',
                default => 'info',
            };
            $current = ['time' => $time, 'channel' => null, 'level' => $level, 'raw' => $line, 'message' => $line, 'context' => null, 'trace' => null];
        }
        if ($current) {
            $entries[] = $current;
        }

        return $entries;
    }

    /** Separates the message, the JSON context and an exception's stack trace. */
    private function splitLaravel(array $entry): array
    {
        $raw = rtrim($entry['raw']);
        $body = preg_replace('/\s\[\]$/', '', $raw) ?? $raw;
        $message = $body;
        $context = null;
        $offset = 0;
        while (($position = strpos($body, ' {', $offset)) !== false) {
            // Laravel writes an exception's stack trace with real line breaks inside the JSON string.
            $decoded = json_decode(str_replace(["\r\n", "\n", "\r"], '\n', trim(substr($body, $position + 1))), true);
            if (is_array($decoded)) {
                $message = substr($body, 0, $position);
                $context = $decoded;

                break;
            }
            $offset = $position + 2;
        }
        $trace = null;
        if (is_array($context) && is_string($context['exception'] ?? null)) {
            $exception = $context['exception'];
            $split = strpos($exception, '[stacktrace]');
            $trace = trim($split !== false ? substr($exception, $split + 12) : '');
            $context['exception'] = trim($split !== false ? substr($exception, 0, $split) : $exception);
        } elseif ($context === null && ($newline = strpos($body, "\n")) !== false) {
            $message = substr($body, 0, $newline);
            $trace = trim(substr($body, $newline + 1));
        }

        return [...$entry, 'message' => trim($message), 'context' => $context, 'trace' => $trace !== '' ? $trace : null];
    }

    private function present(array $entry): array
    {
        $context = $entry['context'];
        $refs = [];
        foreach (['run', 'project', 'preview', 'lane', 'phase', 'tool', 'exit_code'] as $key) {
            if (is_array($context) && isset($context[$key]) && is_scalar($context[$key])) {
                $refs[$key] = (string) $context[$key];
            }
        }
        $time = null;
        if ($entry['time']) {
            try {
                $time = Carbon::parse($entry['time'], config('app.timezone'))->toIso8601String();
            } catch (\Throwable) {
                $time = null;
            }
        }
        // Why it failed, in one line (e.g. "Media run failed" → "LockTimeoutException · …"), so the
        // list shows the cause without opening the entry.
        $reason = [];
        foreach (['exception', 'error', 'message', 'reason'] as $key) {
            $value = is_array($context) ? ($context[$key] ?? null) : null;
            if (! is_string($value) || trim($value) === '' || str_starts_with($value, '[object]')) {
                continue;
            }
            $reason[] = str_contains($value, '\\') && preg_match('/^[A-Za-z_][\w\\\\]*$/', $value) ? class_basename($value) : $value;
        }
        $json = $context !== null ? json_encode($context, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) : null;

        return [
            'id' => substr(hash('sha256', ($entry['time'] ?? '').$entry['raw']), 0, 16),
            'time' => $time,
            'level' => $entry['level'],
            'channel' => $entry['channel'],
            'message' => self::redact(mb_substr((string) $entry['message'], 0, 1000)),
            'reason' => $reason !== [] ? self::redact(mb_substr(implode(' · ', array_unique($reason)), 0, 300)) : null,
            'context' => $json !== null && $json !== false ? self::redact(mb_substr($json, 0, 20000)) : null,
            'trace' => $entry['trace'] ? self::redact(mb_substr($entry['trace'], 0, 20000)) : null,
            'refs' => array_map(fn (string $value): string => self::redact(mb_substr($value, 0, 120)), $refs),
        ];
    }

    /** Counts for the last 24 hours and the errors that repeat most, so a recurring problem stands out. */
    private function summary(array $entries): array
    {
        $since = now()->subDay();
        $counts = ['errors' => 0, 'warnings' => 0];
        $groups = [];
        $lastError = null;
        foreach ($entries as $entry) {
            $serious = in_array($entry['level'], self::SERIOUS, true);
            if ($serious && $lastError === null && $entry['time']) {
                $lastError = $entry['time'];
            }
            try {
                $recent = $entry['time'] && Carbon::parse($entry['time'], config('app.timezone'))->greaterThanOrEqualTo($since);
            } catch (\Throwable) {
                $recent = false;
            }
            if (! $recent || (! $serious && $entry['level'] !== 'warning')) {
                continue;
            }
            $counts[$serious ? 'errors' : 'warnings']++;
            $message = mb_substr((string) $entry['message'], 0, 160);
            $shape = preg_replace(['/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i', '/\d+/'], ['#', '#'], $message) ?? $message;
            $groups[$shape] ??= ['message' => self::redact($message), 'level' => $serious ? 'error' : 'warning', 'count' => 0, 'last' => $entry['time']];
            $groups[$shape]['count']++;
        }
        usort($groups, fn (array $a, array $b): int => [$b['level'] === 'error', $b['count']] <=> [$a['level'] === 'error', $a['count']]);
        $lastIso = null;
        if ($lastError) {
            try {
                $lastIso = Carbon::parse($lastError, config('app.timezone'))->toIso8601String();
            } catch (\Throwable) {
            }
        }

        return [...$counts, 'last_error' => $lastIso, 'top' => array_slice(array_map(function (array $group): array {
            try {
                $group['last'] = $group['last'] ? Carbon::parse($group['last'], config('app.timezone'))->toIso8601String() : null;
            } catch (\Throwable) {
                $group['last'] = null;
            }

            return $group;
        }, $groups), 0, 6)];
    }
}
