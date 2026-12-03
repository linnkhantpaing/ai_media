<?php

namespace App\Notifications;

use App\Jobs\Middleware\UsePlatformMail;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * Password reset mail sent from the light "media-inspect" queue: the page answers at once even when the mail
 * server is slow, and a failed send is retried (1, 5 and 15 minutes later).
 */
class QueuedResetPassword extends ResetPassword implements ShouldQueue
{
    use Queueable;

    public int $tries = 4;

    public function __construct(string $token)
    {
        parent::__construct($token);
        $this->onQueue('media-inspect');
    }

    public function backoff(): array
    {
        return [60, 300, 900];
    }

    public function middleware(object $notifiable, string $channel): array
    {
        return [new UsePlatformMail];
    }
}
