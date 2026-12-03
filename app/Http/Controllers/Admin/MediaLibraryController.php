<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Library\LibraryCatalog;
use App\Services\Library\LibrarySettings;
use App\Services\Library\LibraryUnavailable;
use App\Services\Library\MediaLibrary;
use App\Services\Media\YouTubeGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Admin → Settings → Media Library: tabs & keywords, channels, Editor's Picks, hidden items, YouTube key and usage. */
class MediaLibraryController extends Controller
{
    public function index(LibrarySettings $settings, LibraryCatalog $catalog): Response
    {
        return Inertia::render('admin/media-library', ['settings' => $settings->current(), 'usage' => $this->usage($catalog), 'imports' => app(YouTubeGuard::class)->status(),
            'options' => ['tabs' => LibrarySettings::TABS, 'lengths' => LibrarySettings::LENGTHS, 'countries' => LibrarySettings::COUNTRIES],
            'endpoints' => ['save' => route('admin.library.save', absolute: false), 'key' => route('admin.library.key', absolute: false), 'test' => route('admin.library.test', absolute: false),
                'lookup' => route('admin.library.lookup', absolute: false), 'imports' => route('admin.library.imports', absolute: false), 'resume' => route('admin.library.resume', absolute: false)]]);
    }

    /** Saves tabs, order, channels, picks and hidden items as one version. */
    public function save(Request $request, LibrarySettings $settings): JsonResponse
    {
        $data = $request->validate([
            'revision' => ['required', 'integer', 'min:0'],
            'tabs' => ['required', 'array:'.implode(',', LibrarySettings::TABS)], 'tabs.*.enabled' => ['required', 'boolean'],
            'tabs.*.keywords' => ['present', 'array', 'max:10'], 'tabs.*.keywords.*' => ['string', 'max:40'],
            'tabs.*.length' => ['required', Rule::in(LibrarySettings::LENGTHS)], 'tabs.*.country' => ['required', Rule::in(LibrarySettings::COUNTRIES)],
            'order' => ['required', 'array'], 'order.*' => [Rule::in(LibrarySettings::TABS)],
            'channels' => ['present', 'array', 'max:60'], 'channels.*.id' => ['required', 'regex:/^UC[A-Za-z0-9_-]{22}$/'], 'channels.*.title' => ['required', 'string', 'max:200'],
            'channels.*.thumbnail' => ['nullable', 'url', 'max:500'], 'channels.*.subscribers' => ['nullable', 'integer', 'min:0'],
            'channels.*.tabs' => ['present', 'array'], 'channels.*.tabs.*' => [Rule::in(LibrarySettings::TABS)], 'channels.*.enabled' => ['required', 'boolean'],
            'picks' => ['present', 'array', 'max:60'], 'picks.*.source' => ['required', Rule::in(['youtube', 'archive'])], 'picks.*.id' => ['required', 'string', 'max:100'],
            'picks.*.tab' => ['required', Rule::in([...LibrarySettings::TABS, 'trending', 'free'])], 'picks.*.label' => ['nullable', 'string', 'max:24'],
            'picks.*.title' => ['required', 'string', 'max:300'], 'picks.*.channel' => ['nullable', 'string', 'max:200'], 'picks.*.channel_id' => ['nullable', 'string', 'max:40'],
            'picks.*.thumbnail' => ['nullable', 'url', 'max:500'], 'picks.*.duration' => ['nullable', 'integer', 'min:0'], 'picks.*.views' => ['nullable', 'integer', 'min:0'],
            'picks.*.likes' => ['nullable', 'integer', 'min:0'], 'picks.*.published_at' => ['nullable', 'string', 'max:40'],
            'picks.*.license' => ['nullable', 'string', 'max:20'], 'picks.*.live' => ['nullable', 'string', 'max:12'], 'picks.*.url' => ['required', 'url', 'max:300'],
            'hidden' => ['present', 'array', 'max:500'], 'hidden.*.type' => ['required', Rule::in(['video', 'channel'])], 'hidden.*.id' => ['required', 'string', 'max:100'],
            'hidden.*.title' => ['required', 'string', 'max:300'], 'hidden.*.reason' => ['nullable', 'string', 'max:200'], 'hidden.*.by' => ['nullable', 'string', 'max:120'], 'hidden.*.at' => ['nullable', 'string', 'max:40'],
            'action' => ['nullable', 'string', 'max:30'],
        ]);
        $current = $settings->update($request->user('admin'), (int) $data['revision'], fn (array $config) => [...$config, ...array_intersect_key($data, array_flip(['tabs', 'order', 'channels', 'picks', 'hidden']))],
            'settings_'.preg_replace('/[^a-z_]/', '', (string) ($data['action'] ?? 'saved')));
        Cache::forget('library:channels');

        return response()->json(['settings' => $current]);
    }

    /** Link-import protection: hourly cap, spacing, auto-pause and the imported video cache. */
    public function imports(Request $request, LibrarySettings $settings): JsonResponse
    {
        $data = $request->validate(['revision' => ['required', 'integer', 'min:0'],
            'hourly_max' => ['required', 'integer', 'between:0,10000'], 'gap_seconds' => ['required', 'integer', 'between:0,600'],
            'pause_after' => ['required', 'integer', 'between:0,50'], 'pause_minutes' => ['required', 'integer', 'between:1,1440'],
            'cache_days' => ['required', 'integer', 'between:0,90'], 'cache_gb' => ['required', 'integer', 'between:0,2000']]);
        $imports = array_intersect_key($data, LibrarySettings::IMPORT_DEFAULTS);
        $current = $settings->update($request->user('admin'), (int) $data['revision'], fn (array $config) => [...$config, 'imports' => $imports], 'imports_saved', $imports);
        app(YouTubeGuard::class)->prune();

        return response()->json(['settings' => $current, 'imports' => app(YouTubeGuard::class)->status()]);
    }

    /** Ends an automatic pause of link imports early. */
    public function resumeImports(): JsonResponse
    {
        app(YouTubeGuard::class)->resume();

        return response()->json(['imports' => app(YouTubeGuard::class)->status()]);
    }

    public function key(Request $request, LibrarySettings $settings): JsonResponse
    {
        $data = $request->validate(['revision' => ['required', 'integer', 'min:0'], 'key' => ['nullable', 'string', 'regex:/^[A-Za-z0-9_-]{20,80}$/'], 'clear' => ['sometimes', 'boolean']]);
        $current = $settings->update($request->user('admin'), (int) $data['revision'], fn (array $config) => $config, ($data['clear'] ?? false) ? 'key_removed' : 'key_saved', [], $data['key'] ?? null, (bool) ($data['clear'] ?? false));

        return response()->json(['settings' => $current]);
    }

    public function test(LibraryCatalog $catalog): JsonResponse
    {
        try {
            $ok = $catalog->youtubeReady() && $catalog->test();
        } catch (LibraryUnavailable $failure) {
            return response()->json(['ok' => false, 'reason' => $failure->reason, 'usage' => $this->usage($catalog)]);
        }

        return response()->json(['ok' => $ok, 'reason' => $ok ? null : 'key', 'usage' => $this->usage($catalog)]);
    }

    /** Looks up a channel or a video (YouTube or archive.org) from a pasted link. */
    public function lookup(Request $request, LibraryCatalog $catalog): JsonResponse
    {
        $data = $request->validate(['type' => ['required', Rule::in(['channel', 'video'])], 'url' => ['required', 'string', 'max:300']]);
        try {
            if ($data['type'] === 'channel') {
                $channel = $catalog->channel($data['url']);

                return $channel ? response()->json(['channel' => $channel]) : response()->json(['message' => 'Channel not found. Paste a channel link, @handle or channel ID.'], 422);
            }
            $ref = MediaLibrary::fromUrl($data['url']);
            $video = $ref ? $catalog->detail($ref[0], $ref[1]) : null;
        } catch (LibraryUnavailable $failure) {
            return response()->json(['message' => $failure->reason === 'limit' ? 'Today\'s YouTube quota is used up.' : 'YouTube could not be reached. Check the API key.'], 503);
        }
        if (! $video) {
            return response()->json(['message' => 'Video not found. Paste a YouTube or archive.org link.'], 422);
        }
        unset($video['description']);

        return response()->json(['video' => $video]);
    }

    private function usage(LibraryCatalog $catalog): array
    {
        $day = now()->toDateString();
        $hits = (int) Cache::get('library-hits:'.$day, 0);
        $misses = (int) Cache::get('library-misses:'.$day, 0);
        $sent = Cache::get('library-sent:'.now()->format('o-W'), []);
        uasort($sent, fn ($a, $b) => $b['count'] <=> $a['count']);

        return ['quota' => $catalog->quotaToday(), 'hit_rate' => $hits + $misses ? round($hits / ($hits + $misses) * 100) : null,
            'searches' => array_slice(Cache::get('library-searches:'.now()->format('o-W'), []), 0, 10, true),
            'sent' => array_slice(array_map(fn ($key, $value) => ['key' => $key, ...$value], array_keys($sent), $sent), 0, 10)];
    }
}
