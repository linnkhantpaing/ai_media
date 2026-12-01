<?php

namespace App\Services\Library;

use App\Models\User;
use App\Services\AuditTrail;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Admin curation for the Media Library: tabs (on/off, keywords, default length and country,
 * order), YouTube channels per tab, Editor's Picks, hidden videos/channels and the YouTube
 * Data API key (encrypted). One versioned row, like the other Admin settings.
 */
class LibrarySettings
{
    /** Tabs that search YouTube; Trending, Free Classics and Saved are built in. */
    public const TABS = ['movies', 'series', 'anime', 'football', 'dhamma', 'recaps'];

    public const LENGTHS = ['any', 'short', 'medium', 'long', 'full'];

    public const COUNTRIES = ['world', 'MM', 'TH', 'US', 'GB', 'IN', 'JP', 'KR', 'HK', 'TW', 'PH', 'ID', 'VN'];

    public const DEFAULT_TABS = [
        'movies' => ['enabled' => true, 'keywords' => ['full movie recap', 'movie explained', 'full movie'], 'length' => 'full', 'country' => 'world'],
        'series' => ['enabled' => true, 'keywords' => ['drama recap', 'series explained'], 'length' => 'long', 'country' => 'world'],
        'anime' => ['enabled' => true, 'keywords' => ['anime recap', 'season explained'], 'length' => 'any', 'country' => 'JP'],
        'football' => ['enabled' => true, 'keywords' => ['highlights', 'all goals', 'match recap'], 'length' => 'medium', 'country' => 'world'],
        'dhamma' => ['enabled' => true, 'keywords' => ['dhamma talk', 'meditation'], 'length' => 'long', 'country' => 'MM'],
        'recaps' => ['enabled' => true, 'keywords' => ['recap', 'story explained'], 'length' => 'any', 'country' => 'world'],
    ];

    /**
     * Link-import protection (see YouTubeGuard): downloads per hour for the whole platform, seconds
     * between downloads, bot checks in a row before pausing, pause length, and how long and how much
     * of the imported video cache to keep. 0 turns a guard off.
     */
    public const IMPORT_DEFAULTS = ['hourly_max' => 30, 'gap_seconds' => 20, 'pause_after' => 3, 'pause_minutes' => 45, 'cache_days' => 7, 'cache_gb' => 30];

    public static function imports(mixed $stored): array
    {
        $stored = is_array($stored) ? $stored : [];
        $result = [];
        foreach (self::IMPORT_DEFAULTS as $key => $default) {
            $result[$key] = is_numeric($stored[$key] ?? null) ? max(0, (int) $stored[$key]) : $default;
        }

        return $result;
    }

    public function current(): array
    {
        $row = DB::table('media_library_settings')->orderBy('id')->first();
        $stored = $row ? json_decode((string) $row->configuration, true) : [];
        $stored = is_array($stored) ? $stored : [];
        $tabs = [];
        foreach (self::DEFAULT_TABS as $key => $default) {
            $saved = is_array($stored['tabs'][$key] ?? null) ? $stored['tabs'][$key] : [];
            $tabs[$key] = ['enabled' => (bool) ($saved['enabled'] ?? $default['enabled']), 'keywords' => array_values(array_filter((array) ($saved['keywords'] ?? $default['keywords']), 'is_string')),
                'length' => in_array($saved['length'] ?? null, self::LENGTHS, true) ? $saved['length'] : $default['length'],
                'country' => in_array($saved['country'] ?? null, self::COUNTRIES, true) ? $saved['country'] : $default['country']];
        }
        $order = array_values(array_unique(array_filter((array) ($stored['order'] ?? []), fn ($key) => isset($tabs[$key]))));
        foreach (self::TABS as $key) {
            if (! in_array($key, $order, true)) {
                $order[] = $key;
            }
        }

        return ['revision' => (int) ($row->revision ?? 0), 'tabs' => $tabs, 'order' => $order,
            'channels' => array_values((array) ($stored['channels'] ?? [])), 'picks' => array_values((array) ($stored['picks'] ?? [])),
            'hidden' => array_values((array) ($stored['hidden'] ?? [])), 'imports' => self::imports($stored['imports'] ?? null), 'key_set' => (bool) ($row->youtube_key ?? null),
            'key_hint' => $row?->youtube_key ? '••••••••••••'.substr($this->key() ?? '', -4) : null, 'updated_at' => $row->updated_at ?? null];
    }

    public function key(): ?string
    {
        $value = DB::table('media_library_settings')->orderBy('id')->value('youtube_key');
        if (! $value) {
            return null;
        }
        try {
            return Crypt::decryptString($value);
        } catch (\Throwable) {
            return null;
        }
    }

    /** Applies a change to the configuration; $mutate receives and returns the stored configuration. */
    public function update(User $actor, int $revision, callable $mutate, string $action, array $details = [], ?string $key = null, bool $clearKey = false): array
    {
        return DB::transaction(function () use ($actor, $revision, $mutate, $action, $details, $key, $clearKey): array {
            $row = DB::table('media_library_settings')->orderBy('id')->lockForUpdate()->first();
            if ((int) ($row->revision ?? 0) !== $revision) {
                throw ValidationException::withMessages(['revision' => 'The Media Library settings were changed by someone else. Reload and try again.']);
            }
            $current = $this->current();
            $configuration = $mutate(['tabs' => $current['tabs'], 'order' => $current['order'], 'channels' => $current['channels'], 'picks' => $current['picks'], 'hidden' => $current['hidden'], 'imports' => $current['imports']]);
            $configuration['imports'] = self::imports($configuration['imports'] ?? $current['imports']);
            $values = ['configuration' => json_encode($configuration, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'updated_by' => $actor->id, 'updated_at' => now()];
            if ($key !== null) {
                $values['youtube_key'] = Crypt::encryptString($key);
            } elseif ($clearKey) {
                $values['youtube_key'] = null;
            }
            $row ? DB::table('media_library_settings')->where('id', $row->id)->update([...$values, 'revision' => $row->revision + 1])
                : DB::table('media_library_settings')->insert([...$values, 'revision' => 1, 'created_at' => now()]);
            app(AuditTrail::class)->record('media_library', (string) Str::uuid(), 'settings', 'library.'.$action, 'success', $actor->id, 'media_library', null, 'Media Library', $details);

            return $this->current();
        });
    }

    /** Video and channel IDs hidden from every customer. */
    public function hiddenIds(): array
    {
        $hidden = $this->current()['hidden'];

        return ['video' => array_column(array_filter($hidden, fn ($item) => ($item['type'] ?? '') === 'video'), 'id'),
            'channel' => array_column(array_filter($hidden, fn ($item) => ($item['type'] ?? '') === 'channel'), 'id')];
    }
}
