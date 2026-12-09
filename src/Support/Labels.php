<?php

namespace AmirGaberDev\BugHub\Support;

use Illuminate\Support\Facades\Lang;

/** Readable ar/en names for the values the hub sends (part, app, platform, priority). Unknown values show as they are. */
class Labels
{
    public static function of(string $group, $value): string
    {
        if ($value === null || $value === '') {
            return '—';
        }
        $hub = ['part_names' => 'part_names', 'app_names' => 'app', 'priority_names' => 'priority', 'statuses' => 'status'][$group] ?? null;
        if ($hub && ($l = Meta::label($hub, $value))) {
            return $l;
        }
        // an app is often named after a part (android, backend…): the hub names those under part_names
        if ($group === 'app_names' && ($l = Meta::label('part_names', $value))) {
            return $l;
        }
        $key = 'bughub::messages.' . $group . '.' . strtolower((string) $value);

        return Lang::has($key) ? __($key) : (string) $value;
    }

    public static function app($app, $platform = null): string
    {
        return trim(self::of('app_names', $app) . ($platform ? ' · ' . self::of('platform_names', $platform) : ''));
    }

    public static function dir(): string
    {
        return app()->getLocale() === 'ar' ? 'rtl' : 'ltr';
    }
}
