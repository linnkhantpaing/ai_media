<?php

namespace App\Support;

class StudioTesting
{
    public static function enabled(): bool
    {
        return app()->environment('local') && (bool) config('media.studio_testing', true);
    }

    /** Local Studio testing, or an admin-made tester account: every feature, no plan limits. */
    public static function for(?\App\Models\User $user): bool
    {
        return self::enabled() || (bool) $user?->is_tester;
    }

    public static function policy(array $policy): array
    {
        if (self::enabled()) {
            $policy['max_duration'] = 86400;
        }

        return $policy;
    }
}
