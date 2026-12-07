<?php

namespace App\Http\Controllers;

use App\Models\MediaProject;
use App\Services\Library\LibraryCatalog;
use App\Services\Library\LibrarySettings;
use App\Services\Library\LibraryUnavailable;
use App\Services\Library\MediaLibrary;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Customer Media Library: browse, search, save and send source videos to Studio. */
class LibraryController extends Controller
{
    public const TABS = ['trending', 'movies', 'series', 'anime', 'football', 'dhamma', 'recaps', 'free', 'saved'];

    public function index(Request $request, MediaLibrary $library, LibrarySettings $settings, LibraryCatalog $catalog): Response
    {
        $config = $settings->current();

        return Inertia::render('library/index', [
            'frame' => 'mediaLibrary',
            'plan' => $library->plan($request->user()),
            'tabs' => [...array_values(array_filter($config['order'], fn ($key) => $config['tabs'][$key]['enabled'])), 'free', 'saved'],
            'tabDefaults' => array_map(fn ($tab) => ['length' => $tab['length'], 'country' => $tab['country']], $config['tabs']),
            'pickTabs' => array_values(array_unique(array_column($config['picks'], 'tab'))),
            'youtubeReady' => $catalog->youtubeReady(), 'limited' => $catalog->quotaToday()['exhausted'],
            'savedCounts' => $library->counts($request->user()),
            'endpoints' => ['feed' => route('library.feed', absolute: false), 'video' => route('library.video', ['source' => 'SOURCE', 'id' => 'ID'], false),
                'saved' => route('library.saved', absolute: false), 'send' => route('library.send', absolute: false),
                'billing' => route('account.billing', absolute: false), 'plan' => route('account.plan', absolute: false), 'project' => route('media.upload.page', ['mediaProject' => 'ID'], false)],
        ]);
    }

    public function feed(Request $request, MediaLibrary $library): JsonResponse
    {
        $filters = $request->validate(['tab' => ['required', Rule::in(self::TABS)], 'q' => ['nullable', 'string', 'max:120'], 'source' => ['nullable', Rule::in(['all', 'youtube', 'archive'])],
            'country' => ['nullable', Rule::in(LibrarySettings::COUNTRIES)], 'length' => ['nullable', Rule::in(LibrarySettings::LENGTHS)],
            'uploaded' => ['nullable', Rule::in(['any', 'today', 'week', 'month', 'year'])], 'sort' => ['nullable', Rule::in(['relevance', 'views', 'newest', 'rated', 'title', 'length'])],
            'genre' => ['nullable', 'string', 'max:40'], 'decade' => ['nullable', 'integer', 'between:1900,2020'], 'free' => ['nullable', 'boolean'],
            'status' => ['nullable', Rule::in(['all', 'todo', 'progress', 'done'])], 'page' => ['nullable', 'string', 'max:200']]);
        $filters = [...['q' => '', 'source' => 'all', 'country' => 'world', 'length' => 'any', 'uploaded' => 'any', 'sort' => 'relevance', 'genre' => '', 'free' => false, 'page' => ''], ...array_filter($filters, fn ($v) => $v !== null)];
        if (trim($filters['q']) !== '' && empty($filters['page'])) {
            $week = 'library-searches:'.now()->format('o-W');
            $counts = Cache::get($week, []);
            $key = mb_strtolower(trim($filters['q']));
            $counts[$key] = ($counts[$key] ?? 0) + 1;
            arsort($counts);
            Cache::put($week, array_slice($counts, 0, 200, true), now()->addDays(8));
        }

        return response()->json($library->feed($request->user(), $filters));
    }

    public function video(Request $request, string $source, string $id, MediaLibrary $library, LibraryCatalog $catalog): JsonResponse
    {
        abort_unless(in_array($source, ['youtube', 'archive'], true) && preg_match('/^[A-Za-z0-9._-]{1,100}$/', $id), 404);
        try {
            $item = $catalog->detail($source, $id);
        } catch (LibraryUnavailable $failure) {
            return response()->json(['code' => 'library_'.$failure->reason], 503);
        }
        abort_unless($item, 404);
        $saved = DB::table('media_library_items')->where('user_id', $request->user()->id)->where('source', $source)->where('video_id', $id)->first();
        $project = MediaProject::where('user_id', $request->user()->id)->where('source_url', $item['url'])->latest()->value('id');

        return response()->json(['video' => [...$item, 'saved' => $saved ? ['id' => (int) $saved->id, 'status' => $saved->status, 'note' => (string) $saved->note] : null, 'project' => $project]]);
    }

    public function save(Request $request, MediaLibrary $library): JsonResponse
    {
        $item = $request->validate(['source' => ['required', Rule::in(['youtube', 'archive'])], 'id' => ['required', 'string', 'regex:/^[A-Za-z0-9._-]{1,100}$/'],
            'title' => ['required', 'string', 'max:300'], 'channel' => ['nullable', 'string', 'max:200'], 'thumbnail' => ['nullable', 'url', 'max:500'],
            'duration' => ['nullable', 'integer', 'min:0'], 'license' => ['nullable', 'string', 'max:20']]);

        return response()->json(['item' => $library->save($request->user(), $item), 'counts' => $library->counts($request->user())], 201);
    }

    public function updateSaved(Request $request, MediaLibrary $library): JsonResponse
    {
        $data = $request->validate(['ids' => ['required', 'array', 'min:1', 'max:200'], 'ids.*' => ['integer'], 'status' => ['nullable', Rule::in(['todo', 'progress', 'done'])], 'note' => ['sometimes', 'nullable', 'string', 'max:500']]);
        $library->updateSaved($request->user(), $data['ids'], array_intersect_key($data, array_flip(['status', 'note'])));

        return response()->json(['counts' => $library->counts($request->user())]);
    }

    public function removeSaved(Request $request, MediaLibrary $library): JsonResponse
    {
        $data = $request->validate(['ids' => ['required', 'array', 'min:1', 'max:200'], 'ids.*' => ['integer']]);
        $library->removeSaved($request->user(), $data['ids']);

        return response()->json(['counts' => $library->counts($request->user())]);
    }

    public function send(Request $request, MediaLibrary $library): JsonResponse
    {
        $data = $request->validate(['source' => ['required', Rule::in(['youtube', 'archive'])], 'id' => ['required', 'string', 'regex:/^[A-Za-z0-9._-]{1,100}$/'],
            'workflow' => ['required', Rule::in(MediaLibrary::WORKFLOWS)]]);
        if ($data['source'] === 'youtube' && ! config('media.youtube_import')) {
            return response()->json(['code' => 'library_youtube_coming_soon'], 403);
        }
        try {
            $project = $library->send($request->user(), $data['source'], $data['id'], $data['workflow']);
        } catch (LibraryUnavailable $failure) {
            return response()->json(['code' => 'library_'.$failure->reason], 503);
        }
        $week = 'library-sent:'.now()->format('o-W');
        $sent = Cache::get($week, []);
        $sent[$data['source'].':'.$data['id']] = ['title' => $project->title, 'count' => ($sent[$data['source'].':'.$data['id']]['count'] ?? 0) + 1];
        Cache::put($week, $sent, now()->addDays(8));

        return response()->json(['project' => $project->id, 'redirect' => route('media.upload.page', $project->id, false)], 201);
    }
}
