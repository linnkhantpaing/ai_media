<?php

return [
    'heartbeat_interval' => 5,
    'worker_lock' => storage_path('framework/media-worker.lock'),
    'heartbeat_ttl' => 45,
    // Seconds a stopping worker lets its running child finish before stopping it; stays below Supervisor's stopwaitsecs (60).
    'worker_stop_grace' => 20,
    'poll_milliseconds' => 5000,
    'timezone' => 'Asia/Bangkok',
    // Every media queue (see App\Services\Media\MediaQueues); the split ones stay empty in the single layout.
    'queues' => ['media-inspect', 'media', 'media-ai', 'media-cpu-short', 'media-cpu-long'],

    /*
     * Queues this server's workers take. Uploads arrive on the web server, so it must run
     * "media-inspect"; extra worker servers set MEDIA_WORKER_QUEUES=media and only make videos.
     * Unknown names are ignored; an empty list means every queue.
     */
    'worker_queues' => (function (): array {
        $all = ['media-inspect', 'media', 'media-ai', 'media-cpu-short', 'media-cpu-long'];
        $chosen = array_values(array_intersect($all, array_map('trim', explode(',', (string) env('MEDIA_WORKER_QUEUES', implode(',', $all))))));

        return $chosen === [] ? $all : $chosen;
    })(),
];
