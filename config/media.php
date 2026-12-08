<?php

// A media tool path: the .env value when that file exists, else the bundled copy in storage/app/bin,
// else the usual system locations (apt installs ffmpeg in /usr/bin), so a missing or mistyped .env
// line never leaves the server without video tools.
$tool = function (?string $configured, string $name): string {
    $bundled = storage_path('app/bin/'.$name.(PHP_OS_FAMILY === 'Windows' ? '.exe' : ''));
    foreach (array_filter([$configured, $bundled, '/usr/bin/'.$name, '/usr/local/bin/'.$name, '/opt/homebrew/bin/'.$name, '/snap/bin/'.$name]) as $candidate) {
        if (@is_file($candidate)) {
            return $candidate;
        }
    }

    return $configured ?: $bundled;
};

return [
    'studio_testing' => (bool) env('MEDIA_STUDIO_TESTING', false),
    'storage_limit_bytes' => (int) env('MEDIA_STORAGE_LIMIT_BYTES', 4294967296),
    'max_upload_bytes' => (int) env('MEDIA_MAX_UPLOAD_BYTES', 2147483648),
    'max_duration_seconds' => (int) env('MEDIA_MAX_DURATION_SECONDS', 600),
    'ytdlp' => $tool(env('YTDLP_PATH'), 'yt-dlp'),
    // Importing from a YouTube / Archive.org link in New Project (and sending YouTube videos from the
    // Media Library). Off until YouTube access is set up for the server: the tab shows "Coming soon".
    'youtube_import' => (bool) env('MEDIA_YOUTUBE_IMPORT', false),
    // Separate the background music while the customer reviews the script (Translate / Existing Recap),
    // in one low-priority process, so Generate finds it ready. Set false to separate only at Generate.
    'early_separation' => (bool) env('MEDIA_EARLY_SEPARATION', true),
    // Dub scene clips encoded at the same time (each one exactly as before). 1 = one after another.
    'clip_parallel' => max(1, (int) env('MEDIA_CLIP_PARALLEL', 2)),
    // "single": one "media" queue does every step (as before). "split": Gemini work on "media-ai",
    // separation and render on "media-cpu-short" / "media-cpu-long" (see App\Services\Media\MediaQueues).
    'queue_layout' => env('MEDIA_QUEUE_LAYOUT', 'single') === 'split' ? 'split' : 'single',
    // In the split layout, videos up to this length (seconds) are rendered before longer ones.
    'cpu_short_seconds' => max(1, (int) env('MEDIA_CPU_SHORT_SECONDS', 120)),
    // Offers "Fast" keep-background: the original sound lowered under the narration (ducking), no
    // separation. Off until the owner has listened to it; separation stays the default either way.
    'fast_background' => (bool) env('MEDIA_FAST_BACKGROUND', false),
    // Lines of one video voiced at once (helper processes, ~40 MB each). 1 = one line after another.
    'ai_parallel' => max(1, (int) env('MEDIA_AI_PARALLEL', 3)),
    'ai_parallel_driver' => env('MEDIA_AI_PARALLEL_DRIVER', 'process'),
    // Seconds the voice helpers may run. Laravel stops a helper after 60 s unless told otherwise,
    // which cut paced voicing off mid-line.
    'ai_parallel_timeout' => max(60, (int) env('MEDIA_AI_PARALLEL_TIMEOUT', 1200)),
    // Seconds one job waits for another to finish preparing the same voice scene before doing it itself.
    'scene_lock_wait' => 60,
    // CPU threads one background separation may use. Raise it with the server's CPU count.
    'separation_threads' => max(1, (int) env('MEDIA_SEPARATION_THREADS', 2)),
    'node_binary' => env('MEDIA_NODE_BINARY'),
    'chunk_bytes' => 4 * 1024 * 1024,
    'ffmpeg' => $tool(env('FFMPEG_PATH'), 'ffmpeg'),
    'ffprobe' => $tool(env('FFPROBE_PATH'), 'ffprobe'),
    'font_directory' => storage_path('app/bin/fonts'),
    'gemini_key' => env('GEMINI_API_KEY', ''),
    'gemini_model' => env('GEMINI_MODEL', 'gemini-3.8-flash'),
    'gemini_tts_model' => env('GEMINI_TTS_MODEL', 'gemini-3.8-flash-tts'),
    'gemini_revision' => env('GEMINI_API_REVISION', '2026-05-20'),
    'analysis_concurrency' => 3,
    'analysis_request_timeout' => 180,
    'analysis_slice_seconds' => 600,
    'provider_timeout' => (int) env('MEDIA_PROVIDER_TIMEOUT', 240),
    // ZATLAN Voice: one male and one female narrator, chosen by listening tests (2026-12-06).
    'voices' => ['Orus', 'Sulafat'],
    // Older narrators: saved projects that use them keep working, but they are no longer offered.
    'legacy_voices' => ['Kore' => 'Sulafat', 'Charon' => 'Orus', 'Fenrir' => 'Orus', 'Aoede' => 'Sulafat', 'Leda' => 'Sulafat'],
    // Burmese narration pace every scene is locked to (syllables per second, measured on both voices).
    'narration_pace' => 5.1,
    // Fallback models used automatically after the admin's own list, so a model at Google's limit
    // never stops work. Gemini 4 models are not used. Speech order: closest voice first.
    'auto_text_fallbacks' => ['gemini-3.6-flash', 'gemini-3-flash-preview', 'gemini-3.5-flash-lite'],
    'auto_speech_fallbacks' => ['gemini-3.8-flash-lite-tts', 'gemini-3.1-flash-tts-preview', 'gemini-2.5-flash-preview-tts', 'gemini-2.5-pro-preview-tts'],
    // Measured pace of other speech models (syllables per second), used when a video falls back to them.
    'narration_pace_models' => [],
    'separation_command' => env('MEDIA_SEPARATION_COMMAND'),
    'separation_python' => env('MEDIA_SEPARATION_PYTHON', storage_path('app/bin/separator/.venv/Scripts/python.exe')),
    'separation_models' => env('MEDIA_SEPARATION_MODELS', storage_path('app/bin/separator/models')),
];
