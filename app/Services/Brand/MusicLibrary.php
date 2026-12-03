<?php

namespace App\Services\Brand;

use App\Exceptions\MediaFailure;
use App\Models\MusicTrack;
use App\Models\User;
use App\Services\AuditTrail;
use App\Services\Media\MediaRuntime;
use App\Services\Media\SharedAssets;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

/**
 * Background music the admin uploads (licensed, copyright-safe tracks). Every upload is checked,
 * re-encoded to one MP3 format and levelled to the same loudness, so any track sits under the
 * narration at the customer's chosen volume.
 */
class MusicLibrary
{
    public const MOODS = ['calm', 'suspense', 'epic', 'sad', 'happy', 'action', 'horror', 'romantic'];

    public const MAX_SECONDS = 900;

    public function __construct(private SharedAssets $assets, private MediaRuntime $runtime) {}

    /** Tracks customers can choose. */
    public function catalog(): array
    {
        return MusicTrack::where('active', true)->orderBy('sort')->orderBy('id')->get()
            ->map(fn (MusicTrack $track): array => ['id' => (string) $track->id, 'title' => $track->title, 'mood' => $track->mood, 'duration' => $track->duration,
                'url' => route('media.music', $track->id, absolute: false)])->all();
    }

    /** All tracks for the admin page. */
    public function all(): array
    {
        return MusicTrack::orderBy('sort')->orderBy('id')->get()
            ->map(fn (MusicTrack $track): array => ['id' => $track->id, 'title' => $track->title, 'mood' => $track->mood, 'duration' => $track->duration, 'bytes' => $track->bytes,
                'active' => $track->active, 'sort' => $track->sort, 'url' => route('admin.music.file', $track->id, absolute: false), 'created_at' => $track->created_at?->toIso8601String()])->all();
    }

    public function upload(User $admin, UploadedFile $file, string $title, string $mood): MusicTrack
    {
        $source = $file->getRealPath();
        try {
            $probe = $this->runtime->probe($source);
        } catch (MediaFailure) {
            $probe = [];
        }
        $duration = (float) ($probe['format']['duration'] ?? 0);
        if (! collect($probe['streams'] ?? [])->firstWhere('codec_type', 'audio') || $duration < 5 || $duration > self::MAX_SECONDS) {
            throw ValidationException::withMessages(['file' => 'Choose an MP3, M4A, WAV or OGG music file between 5 seconds and 15 minutes.']);
        }
        $local = Storage::disk('local');
        $name = 'music-upload-'.Str::uuid().'.mp3';
        $target = $local->path($name);
        try {
            // One format and loudness for every track (-20 LUFS sits well under -16 LUFS narration).
            $this->runtime->execute('ffmpeg', ['-nostdin', '-v', 'error', '-y', '-i', $source, '-vn', '-map_metadata', '-1',
                '-af', 'loudnorm=I=-20:TP=-2:LRA=11', '-ar', '44100', '-ac', '2', '-c:a', 'libmp3lame', '-b:a', '192k', $target], timeout: 300, duration: $duration);
            $converted = $this->runtime->probe($target);
            $duration = (float) ($converted['format']['duration'] ?? $duration);
            $track = MusicTrack::create(['title' => $title, 'mood' => $mood, 'path' => 'pending', 'bytes' => filesize($target), 'duration' => round($duration, 3),
                'active' => true, 'sort' => (int) MusicTrack::max('sort') + 1, 'created_by' => $admin->id]);
            $path = 'music/'.$track->id.'-'.Str::lower(Str::random(8)).'.mp3';
            try {
                $profile = $this->assets->put($path, $target, 'audio/mpeg');
            } catch (MediaFailure $failure) {
                $track->delete();
                throw $failure;
            }
            $track->forceFill(['path' => $path, 'profile_id' => $profile])->save();
        } catch (MediaFailure) {
            throw ValidationException::withMessages(['file' => 'This music file could not be processed. Try another file.']);
        } finally {
            $local->delete($name);
        }
        $this->audit($admin, 'music_track_uploaded', $track);

        return $track;
    }

    public function update(User $admin, MusicTrack $track, array $data): void
    {
        $track->forceFill(array_intersect_key($data, array_flip(['title', 'mood', 'active', 'sort'])))->save();
        $this->audit($admin, 'music_track_updated', $track);
    }

    public function delete(User $admin, MusicTrack $track): void
    {
        $this->assets->delete($track->path, $track->profile_id);
        $track->delete();
        $this->audit($admin, 'music_track_deleted', $track);
    }

    /** Local copy for rendering; null when the track was removed or switched off. */
    public function local(string $id): ?string
    {
        $track = $id !== '' ? MusicTrack::where('active', true)->find((int) $id) : null;

        return $track ? $this->assets->local($track->path, $track->profile_id) : null;
    }

    public function response(MusicTrack $track): BinaryFileResponse
    {
        try {
            $file = $this->assets->local($track->path, $track->profile_id);
        } catch (MediaFailure) {
            abort(404);
        }

        return response()->file($file, ['Content-Type' => 'audio/mpeg', 'Cache-Control' => 'private, max-age=86400', 'X-Content-Type-Options' => 'nosniff']);
    }

    private function audit(User $admin, string $action, MusicTrack $track): void
    {
        try {
            app(AuditTrail::class)->record('music_library', (string) Str::uuid(), 'settings', 'music.'.$action, 'success', $admin->id, 'music_track', (string) $track->id, $track->title);
        } catch (Throwable $error) {
            report($error);
        }
    }
}
