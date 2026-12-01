<?php

namespace App\Services\Library;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Media Library data: YouTube Data API v3 (trending charts, searches, channel uploads) and the
 * Internet Archive public-domain feature films. Every response is normalised to the same item
 * shape and cached (24 h searches, 6 h trending). When the daily YouTube quota runs out, the
 * last cached copy is served and marked stale. Quota units used today are counted.
 */
class LibraryCatalog
{
    /** New YouTube searches one customer may start per day (see spendSearch). */
    public const SEARCHES_PER_DAY = 30;

    public const PAGE = 16;

    /** Countries merged into the worldwide trending mix. */
    public const WORLD = ['US', 'GB', 'IN', 'JP', 'KR', 'TH', 'MM', 'PH', 'ID', 'VN'];

    private const API = 'https://www.googleapis.com/youtube/v3/';

    public function __construct(private LibrarySettings $settings) {}

    public function youtubeReady(): bool
    {
        return $this->settings->key() !== null;
    }

    public function quotaToday(): array
    {
        $day = now('America/Los_Angeles')->toDateString();

        return ['used' => (int) Cache::get('library-quota:'.$day, 0), 'limit' => 10000, 'exhausted' => Cache::has('library-quota-out:'.$day)];
    }

    /**
     * One page of a tab. $filters: tab, q, country, length, uploaded, sort, genre, page (cursor), source.
     *
     * @return array{items: list<array>, next: ?string, stale: bool, limited: bool}
     */
    public function page(array $filters): array
    {
        $tab = $filters['tab'];
        if ($tab === 'free' || ($filters['source'] ?? '') === 'archive') {
            return $this->archive($filters);
        }
        if (! $this->youtubeReady()) {
            return ['items' => [], 'next' => null, 'stale' => false, 'limited' => false, 'not_ready' => true];
        }
        if ($tab === 'trending' && trim((string) ($filters['q'] ?? '')) === '') {
            return $this->trending($filters['country'] ?? 'world', (int) ($filters['page'] ?: 1), $filters);
        }
        $config = $this->settings->current();
        $tabConfig = $config['tabs'][$tab] ?? null;
        $channels = array_values(array_filter($config['channels'], fn ($channel) => ($channel['enabled'] ?? true) && in_array($tab, (array) ($channel['tabs'] ?? []), true)));
        if (trim((string) ($filters['q'] ?? '')) === '' && $channels !== [] && in_array($tab, ['dhamma', 'recaps'], true)) {
            return $this->channelUploads($channels, (string) ($filters['page'] ?? ''), $filters);
        }

        $result = $this->search($this->query($filters, $tabConfig), $filters);
        $q = trim((string) ($filters['q'] ?? ''));
        if ($q === '') {
            return $result;
        }
        // YouTube answers any text with loosely related videos ("ssssssss" brings "SSS" anime).
        // Keep only videos that really mention what was typed, and stop paging when a page has none.
        $items = array_values(array_filter($result['items'], fn (array $item) => $this->matches($q, $item)));

        return [...$result, 'items' => $items, 'next' => $items === [] ? null : $result['next']];
    }

    /**
     * True when the video's title, channel or description mentions the search: one word must match,
     * or at least half of several words. A word matches when it appears as typed, or (for Latin
     * words of 4+ letters) as a word one typo away per 5 letters, so "avengrs" still finds "Avengers".
     */
    public function matches(string $query, array $item): bool
    {
        $normalize = fn (string $text) => trim(preg_replace('/[^\p{L}\p{M}\p{N}]+/u', ' ', mb_strtolower($text)));
        $tokens = array_values(array_unique(array_filter(explode(' ', $normalize($query)), fn ($token) => mb_strlen($token) >= 2)));
        if ($tokens === []) {
            return true;
        }
        $haystack = ' '.$normalize(($item['title'] ?? '').' '.($item['channel'] ?? '').' '.($item['description'] ?? '')).' ';
        $words = null;
        $hits = 0;
        foreach ($tokens as $token) {
            if (str_contains($haystack, $token)) {
                $hits++;

                continue;
            }
            if (strlen($token) >= 4 && preg_match('/^[a-z0-9]+$/', $token)) {
                $words ??= array_unique(array_filter(explode(' ', $haystack), fn ($word) => preg_match('/^[a-z0-9]{3,}$/', $word)));
                $allowed = max(1, intdiv(strlen($token), 5));
                foreach ($words as $word) {
                    if (abs(strlen($word) - strlen($token)) <= $allowed && levenshtein($word, $token) <= $allowed) {
                        $hits++;

                        break;
                    }
                }
            }
        }

        return $hits >= (count($tokens) === 1 ? 1 : (int) ceil(count($tokens) / 2));
    }

    private function query(array $filters, ?array $tab): string
    {
        $q = trim((string) ($filters['q'] ?? ''));
        $genre = trim((string) ($filters['genre'] ?? ''));
        if ($q !== '') {
            return trim($q.' '.$genre);
        }
        $keywords = array_values(array_filter($tab['keywords'] ?? []));

        return trim(($genre !== '' ? $genre.' ' : '').($keywords !== [] ? '('.implode('|', array_slice($keywords, 0, 6)).')' : 'movie'));
    }

    // ── YouTube ──────────────────────────────────────────────────────────────

    private function search(string $q, array $filters): array
    {
        $params = ['part' => 'id', 'type' => 'video', 'maxResults' => self::PAGE, 'q' => mb_substr($q, 0, 200), 'safeSearch' => 'moderate',
            'order' => match ($filters['sort'] ?? 'relevance') {
                'views' => 'viewCount', 'newest' => 'date', 'rated' => 'rating', default => 'relevance'
            },
            'videoDuration' => match ($filters['length'] ?? 'any') {
                'short' => 'short', 'medium' => 'medium', 'long', 'full' => 'long', default => 'any'
            }];
        if (($filters['country'] ?? 'world') !== 'world') {
            $params['regionCode'] = $filters['country'];
        }
        if ($after = $this->after($filters['uploaded'] ?? 'any')) {
            $params['publishedAfter'] = $after;
        }
        if ($filters['free'] ?? false) {
            $params['videoLicense'] = 'creativeCommon';
        }
        if (! empty($filters['page'])) {
            $params['pageToken'] = $filters['page'];
        }

        return $this->cached('search:'.sha1(json_encode($params)), 86400, function () use ($params, $filters): array {
            $this->spendSearch($filters['user'] ?? null);
            $response = $this->call('search', $params, 100);
            $ids = array_values(array_filter(array_map(fn ($item) => $item['id']['videoId'] ?? null, $response['items'] ?? [])));
            $items = $this->videos($ids);
            if (($filters['length'] ?? '') === 'full') {
                $items = array_values(array_filter($items, fn ($item) => $item['duration'] >= 3600));
            }

            return ['items' => $items, 'next' => $response['nextPageToken'] ?? null];
        });
    }

    /** Worldwide trending merges the most-popular chart of several countries (1 unit each). */
    private function trending(string $country, int $page, array $filters): array
    {
        $countries = $country === 'world' ? self::WORLD : [$country];
        $result = $this->cached('trending:'.implode(',', $countries), 21600, function () use ($countries): array {
            $all = [];
            foreach ($countries as $code) {
                $response = $this->call('videos', ['part' => 'snippet,contentDetails,statistics,status', 'chart' => 'mostPopular', 'regionCode' => $code, 'maxResults' => 50], 1);
                foreach ($response['items'] ?? [] as $video) {
                    $item = $this->video($video);
                    if ($item) {
                        $all[$item['id']] = $item;
                    }
                }
            }
            usort($all, fn ($a, $b) => $b['views'] <=> $a['views']);

            return ['items' => array_values($all), 'next' => null];
        });
        $items = $this->filterLocal($result['items'], $filters);
        $slice = array_slice($items, ($page - 1) * self::PAGE, self::PAGE);

        return [...$result, 'items' => $slice, 'next' => count($items) > $page * self::PAGE ? (string) ($page + 1) : null];
    }

    /** Latest uploads of Admin's channels for a tab (2 units per channel instead of a 100-unit search). */
    private function channelUploads(array $channels, string $cursor, array $filters): array
    {
        $page = max(1, (int) $cursor ?: 1);
        $result = $this->cached('channels:'.sha1(json_encode(array_column($channels, 'id'))), 21600, function () use ($channels): array {
            $all = [];
            foreach (array_slice($channels, 0, 12) as $channel) {
                $uploads = 'UU'.substr((string) $channel['id'], 2);
                $list = $this->call('playlistItems', ['part' => 'contentDetails', 'playlistId' => $uploads, 'maxResults' => 25], 1);
                foreach ($this->videos(array_map(fn ($item) => $item['contentDetails']['videoId'], $list['items'] ?? [])) as $item) {
                    $all[$item['id']] = $item;
                }
            }
            usort($all, fn ($a, $b) => strcmp($b['published_at'] ?? '', $a['published_at'] ?? ''));

            return ['items' => array_values($all), 'next' => null];
        });
        $items = $this->filterLocal($result['items'], $filters);
        if (($filters['sort'] ?? '') === 'views') {
            usort($items, fn ($a, $b) => $b['views'] <=> $a['views']);
        }

        return [...$result, 'items' => array_slice($items, ($page - 1) * self::PAGE, self::PAGE), 'next' => count($items) > $page * self::PAGE ? (string) ($page + 1) : null];
    }

    /** Full details of up to 50 videos (1 unit). */
    public function videos(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids, fn ($id) => is_string($id) && preg_match('/^[A-Za-z0-9_-]{11}$/', $id))));
        if ($ids === []) {
            return [];
        }
        $response = $this->call('videos', ['part' => 'snippet,contentDetails,statistics,status', 'id' => implode(',', array_slice($ids, 0, 50))], 1);
        $byId = [];
        foreach ($response['items'] ?? [] as $video) {
            if ($item = $this->video($video)) {
                $byId[$item['id']] = $item;
            }
        }

        return array_values(array_filter(array_map(fn ($id) => $byId[$id] ?? null, $ids)));
    }

    /** One video with its description (detail drawer); null when removed or private. */
    public function detail(string $source, string $id): ?array
    {
        if ($source === 'archive') {
            return $this->cached('archive-item:'.$id, 86400, fn () => ['item' => $this->archiveItem($id)])['item'];
        }
        if (! $this->youtubeReady()) {
            return null;
        }

        return $this->cached('video:'.$id, 21600, fn () => ['item' => $this->videos([$id])[0] ?? null])['item'];
    }

    /** Channel lookup for Admin (by URL, @handle or ID). */
    public function channel(string $input): ?array
    {
        $input = trim($input);
        $params = ['part' => 'snippet,statistics'];
        if (preg_match('#(UC[A-Za-z0-9_-]{22})#', $input, $match)) {
            $params['id'] = $match[1];
        } elseif (preg_match('#@([A-Za-z0-9._-]{3,100})#', $input, $match)) {
            $params['forHandle'] = '@'.$match[1];
        } else {
            return null;
        }
        $item = $this->call('channels', $params, 1)['items'][0] ?? null;

        return $item ? ['id' => $item['id'], 'title' => mb_substr((string) $item['snippet']['title'], 0, 200), 'thumbnail' => $item['snippet']['thumbnails']['default']['url'] ?? null,
            'subscribers' => (int) ($item['statistics']['subscriberCount'] ?? 0)] : null;
    }

    public function test(): bool
    {
        return ($this->call('videos', ['part' => 'id', 'chart' => 'mostPopular', 'regionCode' => 'US', 'maxResults' => 1], 1)['items'] ?? null) !== null;
    }

    private function video(array $video): ?array
    {
        $snippet = $video['snippet'] ?? [];
        if (! isset($video['id']) || ($video['status']['privacyStatus'] ?? 'public') !== 'public') {
            return null;
        }
        $thumbs = $snippet['thumbnails'] ?? [];
        $live = $snippet['liveBroadcastContent'] ?? 'none';

        return ['source' => 'youtube', 'id' => (string) $video['id'], 'title' => html_entity_decode((string) ($snippet['title'] ?? ''), ENT_QUOTES),
            'channel' => (string) ($snippet['channelTitle'] ?? ''), 'channel_id' => (string) ($snippet['channelId'] ?? ''),
            'thumbnail' => $thumbs['maxres']['url'] ?? $thumbs['high']['url'] ?? $thumbs['medium']['url'] ?? $thumbs['default']['url'] ?? null,
            'duration' => $this->iso($video['contentDetails']['duration'] ?? ''), 'views' => (int) ($video['statistics']['viewCount'] ?? 0),
            'likes' => (int) ($video['statistics']['likeCount'] ?? 0), 'published_at' => $snippet['publishedAt'] ?? null,
            'license' => ($video['status']['license'] ?? '') === 'creativeCommon' ? 'cc' : 'standard', 'live' => in_array($live, ['live', 'upcoming'], true) ? $live : null,
            'description' => mb_substr((string) ($snippet['description'] ?? ''), 0, 3000), 'url' => 'https://www.youtube.com/watch?v='.$video['id']];
    }

    /**
     * A new (uncached) YouTube search costs 100 of the 10,000 daily units shared by every customer,
     * so one customer may start at most SEARCHES_PER_DAY of them per Pacific day. Cached pages are free.
     */
    private function spendSearch(?int $user): void
    {
        if ($user === null) {
            return;
        }
        $key = 'library-searches:'.$user.':'.now('America/Los_Angeles')->toDateString();
        Cache::add($key, 0, now()->addDays(2));
        if (Cache::increment($key) > self::SEARCHES_PER_DAY) {
            throw new LibraryUnavailable('limit');
        }
    }

    private function call(string $endpoint, array $params, int $units): array
    {
        $day = now('America/Los_Angeles')->toDateString();
        if (Cache::has('library-quota-out:'.$day)) {
            throw new LibraryUnavailable('limit');
        }
        $response = Http::timeout(15)->acceptJson()->get(self::API.$endpoint, [...$params, 'key' => $this->settings->key()]);
        Cache::add('library-quota:'.$day, 0, now()->addDays(2));
        Cache::increment('library-quota:'.$day, $units);
        if ($response->status() === 403 && in_array($response->json('error.errors.0.reason'), ['quotaExceeded', 'dailyLimitExceeded', 'rateLimitExceeded'], true)) {
            Cache::put('library-quota-out:'.$day, true, now()->addDay());
            throw new LibraryUnavailable('limit');
        }
        if (! $response->successful()) {
            throw new LibraryUnavailable($response->status() === 400 || $response->status() === 403 ? 'key' : 'network');
        }

        return (array) $response->json();
    }

    // ── Internet Archive (public domain) ────────────────────────────────────

    private function archive(array $filters): array
    {
        $page = max(1, (int) ($filters['page'] ?: 1));
        $q = 'collection:feature_films AND mediatype:movies';
        if ($decade = (int) ($filters['decade'] ?? 0)) {
            $q .= ' AND year:['.$decade.' TO '.($decade + 9).']';
        }
        $genre = preg_replace('/[^A-Za-z -]/', '', (string) ($filters['genre'] ?? ''));
        if ($genre !== '') {
            $q .= ' AND subject:("'.$genre.'")';
        }
        $text = trim(preg_replace('/["\\\\():]/', ' ', (string) ($filters['q'] ?? '')));
        if ($text !== '') {
            $q .= ' AND title:('.$text.')';
        }
        $sort = match ($filters['sort'] ?? '') {
            'newest' => 'publicdate desc', 'title' => 'titleSorter asc', default => 'downloads desc'
        };
        $params = ['q' => $q, 'fl' => ['identifier', 'title', 'year', 'downloads', 'runtime', 'description', 'licenseurl'], 'sort' => [$sort], 'rows' => self::PAGE, 'page' => $page, 'output' => 'json'];

        return $this->cached('archive:'.sha1(json_encode($params)), 86400, function () use ($params, $page): array {
            $response = Http::timeout(20)->acceptJson()->get('https://archive.org/advancedsearch.php', $params);
            if (! $response->successful()) {
                throw new LibraryUnavailable('network');
            }
            $docs = (array) $response->json('response.docs', []);
            $total = (int) $response->json('response.numFound', 0);

            return ['items' => array_values(array_map(fn ($doc) => $this->archiveDoc($doc), $docs)), 'next' => $total > $page * self::PAGE && $page < 20 ? (string) ($page + 1) : null];
        }, archive: true);
    }

    private function archiveDoc(array $doc): array
    {
        $id = (string) $doc['identifier'];
        $description = is_array($doc['description'] ?? null) ? implode("\n", $doc['description']) : (string) ($doc['description'] ?? '');

        return ['source' => 'archive', 'id' => $id, 'title' => mb_substr((string) (is_array($doc['title'] ?? null) ? $doc['title'][0] : ($doc['title'] ?? $id)), 0, 300),
            'channel' => 'Internet Archive', 'channel_id' => '', 'thumbnail' => 'https://archive.org/services/img/'.$id,
            'duration' => $this->runtime($doc['runtime'] ?? ''), 'views' => (int) ($doc['downloads'] ?? 0), 'likes' => 0,
            'published_at' => isset($doc['year']) ? $doc['year'].'-01-01T00:00:00Z' : null, 'license' => 'public_domain', 'live' => null,
            'description' => mb_substr(strip_tags($description), 0, 3000), 'url' => 'https://archive.org/details/'.$id];
    }

    private function archiveItem(string $id): ?array
    {
        if (! preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,99}$/', $id)) {
            return null;
        }
        $response = Http::timeout(20)->acceptJson()->get('https://archive.org/metadata/'.$id);
        $meta = $response->successful() ? (array) $response->json('metadata', []) : [];
        if ($meta === []) {
            return null;
        }

        return $this->archiveDoc([...$meta, 'identifier' => $id, 'downloads' => (int) $response->json('item.downloads', 0)]);
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    /** Cache with a stale fallback: fresh for $ttl, kept 7 days to serve when the quota runs out. */
    private function cached(string $key, int $ttl, callable $fetch, bool $archive = false): array
    {
        $key = 'library:'.$key;
        $hit = Cache::get($key);
        if (is_array($hit) && CarbonImmutable::parse($hit['at'])->addSeconds($ttl)->isFuture()) {
            Cache::increment('library-hits:'.now()->toDateString());

            return [...$hit['data'], 'stale' => false, 'limited' => false];
        }
        try {
            $data = $fetch();
        } catch (LibraryUnavailable $failure) {
            if (is_array($hit)) {
                return [...$hit['data'], 'stale' => true, 'limited' => $failure->reason === 'limit'];
            }
            throw $failure;
        }
        Cache::put($key, ['at' => now()->toIso8601String(), 'data' => $data], now()->addDays(7));
        Cache::increment('library-misses:'.now()->toDateString());

        return [...$data, 'stale' => false, 'limited' => false];
    }

    private function filterLocal(array $items, array $filters): array
    {
        $min = match ($filters['length'] ?? 'any') {
            'medium' => 240, 'long' => 1200, 'full' => 3600, default => 0
        };
        $max = match ($filters['length'] ?? 'any') {
            'short' => 240, 'medium' => 1200, default => PHP_INT_MAX
        };
        $after = $this->after($filters['uploaded'] ?? 'any');

        return array_values(array_filter($items, fn ($item) => $item['duration'] >= $min && $item['duration'] <= $max
            && (! $after || ($item['published_at'] ?? '') >= $after) && (! ($filters['free'] ?? false) || $item['license'] !== 'standard')));
    }

    private function after(string $uploaded): ?string
    {
        $date = match ($uploaded) {
            'today' => now()->subDay(), 'week' => now()->subWeek(), 'month' => now()->subMonth(), 'year' => now()->subYear(), default => null
        };

        return $date?->utc()->format('Y-m-d\TH:i:s\Z');
    }

    private function iso(string $duration): int
    {
        if (! preg_match('/^P(?:(\d+)D)?(?:T(?:(\d+)H)?(?:(\d+)M)?(?:(\d+)S)?)?$/', $duration, $m)) {
            return 0;
        }

        return ((int) ($m[1] ?? 0)) * 86400 + ((int) ($m[2] ?? 0)) * 3600 + ((int) ($m[3] ?? 0)) * 60 + (int) ($m[4] ?? 0);
    }

    private function runtime(mixed $runtime): int
    {
        $runtime = trim((string) (is_array($runtime) ? ($runtime[0] ?? '') : $runtime));
        if (preg_match('/^(?:(\d+):)?(\d{1,2}):(\d{2})$/', $runtime, $m)) {
            return ((int) $m[1]) * 3600 + ((int) $m[2]) * 60 + (int) $m[3];
        }
        if (preg_match('/(\d+)\s*(?:min|minutes|mins)/i', $runtime, $m)) {
            return (int) $m[1] * 60;
        }

        return 0;
    }
}
