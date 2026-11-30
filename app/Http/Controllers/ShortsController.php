<?php

namespace App\Http\Controllers;

use App\Exceptions\MediaFailure;
use App\Models\MediaProject;
use App\Services\Media\MediaStorage;
use App\Services\Media\ShortsPlanner;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** Shorts Maker: save the reviewed clips, and serve each exported clip and its poster. */
class ShortsController extends Controller
{
    public function update(Request $request, string $mediaProject): JsonResponse
    {
        $data = $request->validate(['revision' => ['required', 'string'], 'clips' => ['required', 'array', 'min:1', 'max:10'],
            'clips.*.scene_id' => ['required', 'string', 'max:64'], 'clips.*.start' => ['required', 'numeric', 'min:0'], 'clips.*.end' => ['required', 'numeric', 'gt:clips.*.start'],
            'clips.*.title' => ['nullable', 'string', 'max:80'], 'clips.*.included' => ['required', 'boolean'],
            'clips.*.beats' => ['sometimes', 'array', 'max:400'], 'clips.*.beats.*.text' => ['required', 'string', 'max:80'], 'clips.*.beats.*.highlight' => ['nullable', 'string', 'max:80']]);
        DB::transaction(function () use ($request, $mediaProject, $data): void {
            $project = MediaProject::where('user_id', $request->user()->id)->lockForUpdate()->findOrFail($mediaProject);
            abort_unless(($project->settings['workflow'] ?? '') === 'shorts' && $project->status === 'awaiting_review' && ! $project->busy(), 409);
            if (! hash_equals(hash('sha256', json_encode($project->lines ?? [])), $data['revision'])) {
                throw ValidationException::withMessages(['clips' => 'The clips changed in another tab. Reload before saving.']);
            }
            $saved = collect($project->lines ?? [])->keyBy('scene_id');
            $duration = (float) $project->metadata['duration'];
            $events = [];
            foreach ($project->activeRun?->artifacts['catalog'] ?? [] as $chapter) {
                foreach ($chapter['events'] ?? [] as $event) {
                    $events[] = ['start' => (float) $event['start'], 'end' => (float) $event['end'], 'text' => (string) ($event['source_text'] ?? '')];
                }
            }
            $clips = [];
            foreach (array_values($data['clips']) as $i => $input) {
                $clip = $saved[$input['scene_id']] ?? null;
                if (! $clip) {
                    throw ValidationException::withMessages(['clips.'.$i => 'This clip no longer exists. Reload the project.']);
                }
                $start = round((float) $input['start'], 2);
                $end = round(min($duration, (float) $input['end']), 2);
                if ($end - $start < 3 || $end - $start > 180) {
                    throw ValidationException::withMessages(['clips.'.$i.'.end' => 'A short must be between 3 seconds and 3 minutes long.']);
                }
                $beats = $clip['beats'] ?? [];
                if (isset($input['beats']) && count($input['beats']) === count($beats)) {
                    foreach ($beats as $b => &$beat) {
                        $beat['text'] = trim(preg_replace('/\s+/u', ' ', $input['beats'][$b]['text']));
                        $highlight = trim((string) ($input['beats'][$b]['highlight'] ?? $beat['highlight'] ?? ''));
                        $beat['highlight'] = $highlight !== '' && str_contains($beat['text'], $highlight) ? $highlight : '';
                    }
                    unset($beat);
                }
                if ($start !== (float) $clip['start'] || $end !== (float) $clip['end']) {
                    $beats = app(ShortsPlanner::class)->beats(array_values(array_filter($beats, fn ($beat) => $beat['end'] > $start && $beat['start'] < $end)), $start, $end, $events);
                }
                $title = trim((string) ($input['title'] ?? ''));
                $clips[] = [...$clip, 'index' => $i, 'start' => $start, 'end' => $end, 'title' => mb_substr($title, 0, 80), 'text' => $title !== '' ? $title : 'Clip '.($i + 1),
                    'included' => (bool) $input['included'], 'beats' => array_values(array_filter($beats, fn ($beat) => trim($beat['text']) !== ''))];
            }
            if (! collect($clips)->contains('included', true)) {
                throw ValidationException::withMessages(['clips' => 'Keep at least one clip.']);
            }
            $project->forceFill(['lines' => $clips])->save();
            $project->activeRun()->update(['lines' => $clips]);
        });

        return app(MediaProjectController::class)->status($request, $mediaProject);
    }

    public function file(Request $request, string $mediaProject, int $index, string $kind): BinaryFileResponse
    {
        $project = MediaProject::where('user_id', $request->user()->id)->findOrFail($mediaProject);
        $clip = collect($project->metadata['shorts'] ?? [])->values()->get($index);
        abort_unless($clip, 404);
        $path = $kind === 'poster' ? ($clip['poster'] ?? null) : ($clip['path'] ?? null);
        abort_unless($path, 404);
        try {
            $file = app(MediaStorage::class)->materialize($project, $path);
        } catch (MediaFailure) {
            abort(404);
        }
        if ($kind === 'video' && $request->boolean('download')) {
            $name = (Str::slug($clip['title'] ?? '') ?: Str::slug($project->title) ?: 'short').'-'.($index + 1).'.mp4';

            return response()->download($file, $name);
        }

        return response()->file($file, ['Content-Type' => $kind === 'poster' ? 'image/jpeg' : 'video/mp4', 'Cache-Control' => 'private, max-age=600']);
    }

    /** Adds the Shorts links and the exported clip list to a project's Studio data. */
    public static function present(MediaProject $project): array
    {
        $template = fn (int $index, string $kind) => route('media.shorts.file', ['mediaProject' => $project->id, 'index' => $index, 'kind' => $kind], absolute: false);

        return array_values(array_map(fn (array $clip, int $i) => [
            'index' => $i, 'title' => $clip['title'] ?? '', 'start' => $clip['start'] ?? 0, 'end' => $clip['end'] ?? 0, 'duration' => $clip['duration'] ?? 0,
            'bytes' => $clip['bytes'] ?? 0, 'width' => $clip['width'] ?? 0, 'height' => $clip['height'] ?? 0,
            'video' => $template($i, 'video'), 'poster' => $template($i, 'poster'), 'download' => $template($i, 'video').'?download=1',
        ], array_values($project->metadata['shorts'] ?? []), array_keys(array_values($project->metadata['shorts'] ?? []))));
    }
}
