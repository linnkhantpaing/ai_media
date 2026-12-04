<?php

namespace App\Services\Library;

use App\Exceptions\MediaFailure;
use App\Jobs\ImportYouTubeVideo;
use App\Models\MediaProject;
use App\Models\User;
use App\Services\Media\YouTubeImports;
use App\Services\PackageCatalog;
use App\Services\UsageLedger;
use App\Support\MediaSettings;
use App\Support\StudioTesting;
use App\Support\YouTubeUrl;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Customer Media Library: feeds with the "hot" carousel and Editor's Picks, saved videos with a
 * to-do status, and Send to Studio. Every customer may browse and save; sending checks the
 * plan (workflow access, maximum video length and minutes left) on the server.
 */
class MediaLibrary
{
    public const WORKFLOWS = ['movie', 'translate', 'subtitles', 'shorts'];

    public function __construct(private LibraryCatalog $catalog, private LibrarySettings $settings) {}

    /** What the customer's plan allows, for the cards and the send dialog. */
    public function plan(User $user): array
    {
        $ledger = app(UsageLedger::class);
        if (StudioTesting::for($user)) {
            return ['active' => true, 'testing' => true, 'workflows' => array_fill_keys(self::WORKFLOWS, ['access' => 'included', 'max' => null, 'available' => null])];
        }
        $assignment = $user->currentPackageAssignment;
        $definition = $assignment?->effectiveSnapshot()['definition'] ?? [];
        $anchor = $assignment?->allowance_starts_at ?? $assignment?->starts_at;
        $shared = null;
        if ($assignment) {
            $balance = $ledger->balances($user->id, $anchor);
            $shared = max(0, (int) ($definition['included_seconds'] ?? 0) + $ledger->credits($user->id, $anchor) - $balance['seconds'] - $balance['reserved_seconds']);
        }
        $workflows = [];
        foreach ($assignment ? $ledger->workflowBalances($user->id, $assignment) : [] as $key => $rule) {
            $packageMax = (int) ($definition['max_video_seconds'] ?? 0) ?: null;
            $max = $rule['max_video_seconds'] !== null && $packageMax !== null ? min($rule['max_video_seconds'], $packageMax) : ($rule['max_video_seconds'] ?? $packageMax);
            $workflows[$key] = ['access' => $rule['access'], 'max' => $max, 'available' => $rule['minutes'] === null ? $shared : $rule['available']];
        }
        foreach (self::WORKFLOWS as $key) {
            $workflows[$key] ??= ['access' => 'locked', 'max' => null, 'available' => 0];
        }

        return ['active' => $ledger->hasProcessingAccess($user), 'testing' => false, 'workflows' => $workflows];
    }

    /** Reason a video cannot be sent to a workflow, or null when it fits. */
    public function blocker(array $plan, string $workflow, int $duration): ?string
    {
        $rule = $plan['workflows'][$workflow] ?? null;
        if (! $plan['active']) {
            return 'no_plan';
        }
        if (! $rule || $rule['access'] !== 'included') {
            return 'not_included';
        }
        if ($rule['max'] !== null && $duration > $rule['max']) {
            return 'too_long';
        }
        if ($rule['available'] !== null && $duration > $rule['available']) {
            return 'no_minutes';
        }

        return null;
    }

    /** One page for a tab, decorated with saved/made flags; page 1 also carries the hot carousel and picks. */
    public function feed(User $user, array $filters): array
    {
        if ($filters['tab'] === 'saved') {
            return $this->saved($user, $filters);
        }
        $first = empty($filters['page']);
        try {
            $page = $this->catalog->page([...$filters, 'user' => $user->id]);
        } catch (LibraryUnavailable $failure) {
            return ['items' => [], 'hot' => [], 'picks' => [], 'next' => null, 'stale' => false, 'limited' => $failure->reason === 'limit', 'error' => $failure->reason];
        }
        $hidden = $this->settings->hiddenIds();
        $items = array_values(array_filter($page['items'], fn ($item) => ! in_array($item['id'], $hidden['video'], true) && ! in_array($item['channel_id'], $hidden['channel'], true)));
        $hot = [];
        if ($first && ($filters['q'] ?? '') === '') {
            $ranked = $items;
            usort($ranked, fn ($a, $b) => $b['views'] <=> $a['views']);
            $hot = array_slice($ranked, 0, 6);
            $hotIds = array_column($hot, 'id');
            $items = array_values(array_filter($items, fn ($item) => ! in_array($item['id'], $hotIds, true)));
        }
        $picks = $first ? array_values(array_filter($this->settings->current()['picks'], fn ($pick) => ($pick['tab'] ?? '') === $filters['tab'])) : [];

        return ['items' => $this->decorate($user, $items), 'hot' => $this->decorate($user, $hot), 'picks' => $this->decorate($user, $picks),
            'next' => $page['next'], 'stale' => $page['stale'] ?? false, 'limited' => $page['limited'] ?? false, 'not_ready' => $page['not_ready'] ?? false, 'error' => null];
    }

    private function decorate(User $user, array $items): array
    {
        if ($items === []) {
            return [];
        }
        $saved = DB::table('media_library_items')->where('user_id', $user->id)->whereIn('video_id', array_column($items, 'id'))->get(['id', 'source', 'video_id', 'status'])->keyBy(fn ($row) => $row->source.':'.$row->video_id);
        $made = MediaProject::where('user_id', $user->id)->whereIn('source_url', array_column($items, 'url'))->pluck('id', 'source_url');

        return array_map(function (array $item) use ($saved, $made): array {
            $row = $saved[$item['source'].':'.$item['id']] ?? null;
            unset($item['description']);

            return [...$item, 'saved' => $row ? ['id' => (int) $row->id, 'status' => $row->status] : null, 'project' => isset($made[$item['url']]) ? $made[$item['url']] : null];
        }, $items);
    }

    // ── Saved ────────────────────────────────────────────────────────────────

    public function saved(User $user, array $filters): array
    {
        // A saved video whose project was deleted returns to To do; one whose project finished moves to Done.
        DB::table('media_library_items')->where('user_id', $user->id)->whereNotNull('media_project_id')
            ->whereNotIn('media_project_id', MediaProject::where('user_id', $user->id)->select('id'))
            ->update(['media_project_id' => null, 'status' => DB::raw("CASE WHEN status = 'progress' THEN 'todo' ELSE status END"), 'updated_at' => now()]);
        DB::table('media_library_items')->where('user_id', $user->id)->where('status', 'progress')->whereNotNull('media_project_id')
            ->whereIn('media_project_id', MediaProject::where('user_id', $user->id)->where('status', 'completed')->select('id'))->update(['status' => 'done', 'updated_at' => now()]);
        $query = DB::table('media_library_items')->where('user_id', $user->id)
            ->when(in_array($filters['status'] ?? '', ['todo', 'progress', 'done'], true), fn ($q) => $q->where('status', $filters['status']));
        match ($filters['sort'] ?? '') {
            'title' => $query->orderBy('title'), 'length' => $query->orderByDesc('duration'), default => $query->orderByDesc('id')
        };
        $page = max(1, (int) ($filters['page'] ?: 1));
        $rows = $query->forPage($page, LibraryCatalog::PAGE + 1)->get();
        $items = $rows->take(LibraryCatalog::PAGE)->map(fn ($row) => $this->savedItem($row))->all();

        return ['items' => $items, 'hot' => [], 'picks' => [], 'next' => $rows->count() > LibraryCatalog::PAGE ? (string) ($page + 1) : null,
            'stale' => false, 'limited' => false, 'not_ready' => false, 'error' => null, 'counts' => $this->counts($user)];
    }

    public function counts(User $user): array
    {
        $counts = DB::table('media_library_items')->where('user_id', $user->id)->groupBy('status')->selectRaw('status, COUNT(*) as n')->pluck('n', 'status');

        return ['all' => (int) $counts->sum(), 'todo' => (int) ($counts['todo'] ?? 0), 'progress' => (int) ($counts['progress'] ?? 0), 'done' => (int) ($counts['done'] ?? 0)];
    }

    private function savedItem(object $row): array
    {
        $url = $row->source === 'archive' ? 'https://archive.org/details/'.$row->video_id : 'https://www.youtube.com/watch?v='.$row->video_id;

        return ['source' => $row->source, 'id' => $row->video_id, 'title' => $row->title, 'channel' => (string) $row->channel, 'channel_id' => '', 'thumbnail' => $row->thumbnail,
            'duration' => (int) $row->duration, 'views' => 0, 'likes' => 0, 'published_at' => null, 'license' => $row->license, 'live' => null, 'url' => $url,
            'saved' => ['id' => (int) $row->id, 'status' => $row->status, 'note' => (string) $row->note], 'project' => $row->media_project_id];
    }

    public function save(User $user, array $item): array
    {
        DB::table('media_library_items')->insertOrIgnore(['user_id' => $user->id, 'source' => $item['source'], 'video_id' => $item['id'], 'title' => mb_substr($item['title'], 0, 300),
            'channel' => mb_substr((string) ($item['channel'] ?? ''), 0, 200), 'thumbnail' => mb_substr((string) ($item['thumbnail'] ?? ''), 0, 500) ?: null,
            'duration' => (int) ($item['duration'] ?? 0), 'license' => in_array($item['license'] ?? '', ['cc', 'public_domain'], true) ? $item['license'] : 'standard',
            'status' => 'todo', 'created_at' => now(), 'updated_at' => now()]);

        return $this->savedItem(DB::table('media_library_items')->where('user_id', $user->id)->where('source', $item['source'])->where('video_id', $item['id'])->first());
    }

    public function updateSaved(User $user, array $ids, array $changes): void
    {
        $values = array_filter(['status' => $changes['status'] ?? null, 'note' => array_key_exists('note', $changes) ? (string) $changes['note'] : null], fn ($value) => $value !== null);
        DB::table('media_library_items')->where('user_id', $user->id)->whereIn('id', $ids)->update([...$values, 'updated_at' => now()]);
    }

    public function removeSaved(User $user, array $ids): void
    {
        DB::table('media_library_items')->where('user_id', $user->id)->whereIn('id', $ids)->delete();
    }

    // ── Send to Studio ───────────────────────────────────────────────────────

    /** Starts the import for a library video and returns the new project; the plan is checked here. */
    public function send(User $user, string $source, string $id, string $workflow): MediaProject
    {
        $item = $this->catalog->detail($source, $id);
        if (! $item) {
            throw ValidationException::withMessages(['video' => 'This video is no longer available.']);
        }
        if ($item['live']) {
            throw ValidationException::withMessages(['video' => 'Live streams can be used after they end.']);
        }
        $reason = $this->blocker($this->plan($user), $workflow, (int) $item['duration']);
        if ($reason !== null) {
            $label = PackageCatalog::LABELS[$workflow] ?? $workflow;
            throw ValidationException::withMessages(['workflow' => match ($reason) {
                'no_plan' => 'Choose a plan to start creating.',
                'not_included' => $label.' is not included in your plan. Upgrade to use it.',
                'too_long' => 'This video is longer than your plan allows for '.$label.'.',
                default => 'Not enough minutes left for this video. Buy minutes or choose a shorter video.',
            }]);
        }
        // Library videos arrive through the link import, so the plan must include YouTube Import (as in Studio).
        $assignment = $user->currentPackageAssignment;
        if (! StudioTesting::for($user) && $assignment && ! PackageCatalog::features($assignment->effectiveSnapshot()['definition'] ?? [])['youtube']) {
            throw ValidationException::withMessages(['workflow' => 'YouTube Import is not included in your plan. Upgrade to send library videos to Studio.']);
        }
        try {
            $project = app(YouTubeImports::class)->initialize($user->id, ['client_id' => (string) Str::uuid(), 'url' => $item['url'], 'title' => mb_substr($item['title'], 0, 250)]);
        } catch (MediaFailure $failure) {
            throw ValidationException::withMessages(['video' => match ($failure->reason) {
                'youtube_paused' => 'YouTube link imports are paused for a while. Upload the video file instead, or try again later.',
                'youtube_busy' => 'Many YouTube imports are running right now. Try again in a little while, or upload the video file.',
                'youtube_daily_limit' => 'You have used today\'s YouTube link imports for your plan. Upload the video file, or try again tomorrow.',
                'storage_limit' => 'Not enough storage left for this video. Free up space or upgrade your plan.',
                'server_disk_low', 'insufficient_storage' => 'The server is short of working space right now. Try again in a few minutes.',
                default => 'This video could not be sent to Studio. Try again, or upload the video file.',
            }]);
        }
        $project->forceFill(['settings' => MediaSettings::normalize([...$project->settings, 'workflow' => $workflow,
            'mode' => in_array($workflow, ['subtitles', 'shorts'], true) ? 'subs' : 'dub', 'output' => 'burn'])])->save();
        ImportYouTubeVideo::dispatch($project->id)->afterCommit();
        $saved = DB::table('media_library_items')->where('user_id', $user->id)->where('source', $source)->where('video_id', $id);
        if ($saved->exists()) {
            $saved->update(['status' => 'progress', 'media_project_id' => $project->id, 'updated_at' => now()]);
        }

        return $project;
    }

    /** Normalises a pasted YouTube or archive.org link to [source, id]. */
    public static function fromUrl(string $url): ?array
    {
        $normal = YouTubeUrl::normalize($url);

        return $normal === null ? null : [YouTubeUrl::isArchive($normal) ? 'archive' : 'youtube', YouTubeUrl::id($normal)];
    }
}
