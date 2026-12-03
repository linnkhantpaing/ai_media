<?php

namespace App\Jobs\Middleware;

use App\Support\PlatformMailConfig;
use Closure;

/** Queued mail sends through the SMTP saved in General Settings, like a web request would. */
class UsePlatformMail
{
    public function handle(object $job, Closure $next): mixed
    {
        PlatformMailConfig::apply();

        return $next($job);
    }
}
