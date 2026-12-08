<?php

return [
    'heartbeat_interval' => 5,
    'worker_lock' => storage_path('framework/media-worker.lock'),
    'heartbeat_ttl' => 45,
    // Seconds a stopping worker lets its running child finish before stopping it; stays below Supervisor's stopwaitsecs (60).
    'worker_stop_grace' => 20,
    'poll_milliseconds' => 5000,
    'timezone' => 'Asia/Bangkok',
    // Admin → Operations → Error Logs: how much of the end of a log file is read (bytes), and other
    // log files the admin may read besides storage/logs, e.g. the worker and web server logs:
    // ADMIN_EXTRA_LOGS=/var/log/supervisor/zatlan-worker.log,/var/log/nginx/error.log
    'log_scan_bytes' => max(65536, (int) env('ADMIN_LOG_SCAN_BYTES', 6 * 1024 * 1024)),
    'extra_logs' => array_values(array_filter(array_map('trim', explode(',', (string) env('ADMIN_EXTRA_LOGS', ''))))),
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
