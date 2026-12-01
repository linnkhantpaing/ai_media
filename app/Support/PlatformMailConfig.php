<?php

namespace App\Support;

use App\Services\GeneralSettings;

/**
 * Points Laravel's mailer at the SMTP saved in General Settings. Web requests do this in
 * ApplyPlatformSettings; queued mail runs in a worker, so the mail job does it before sending.
 */
final class PlatformMailConfig
{
    /** Applies the saved SMTP (or the "array" mailer when outgoing mail is off). Returns false when it is off. */
    public static function apply(): bool
    {
        $settings = app(GeneralSettings::class);
        $state = $settings->current();
        config(['app.name' => $state['configuration']['name']]);
        $smtp = $state['configuration']['smtp'];
        if (! $smtp['enabled']) {
            config(['mail.default' => 'array']);

            return false;
        }
        config(['mail.default' => 'platform', 'mail.mailers.platform' => $settings->mailConfig($smtp),
            'mail.reply_to' => $smtp['reply_to'] ? ['address' => $smtp['reply_to']] : null,
            'mail.from' => ['name' => $smtp['from_name'], 'address' => $smtp['from_email']]]);
        app('mail.manager')->purge('platform');

        return true;
    }
}
