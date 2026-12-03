<?php

namespace App\Notifications;

use App\Jobs\Middleware\UsePlatformMail;
use App\Support\BrandedMail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Log;

/**
 * Login information mail, sent from the light "media-inspect" queue so the admin page answers at
 * once even when the mail server is slow; a failed send is retried 1, 5 and 15 minutes later.
 */
class CustomerWelcome extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 4;

    public function __construct(
        public string $resetUrl,
        public string $loginUrl,
        public string $platformName,
        public int $expiresMinutes = 60,
    ) {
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

    public function failed(\Throwable $exception): void
    {
        Log::warning('Login information email could not be delivered.', ['type' => $exception::class]);
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return BrandedMail::welcome($notifiable, $this->resetUrl, $this->loginUrl, $this->expiresMinutes)->mailer('platform');
    }
}
