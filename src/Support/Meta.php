<?php

namespace AmirGaberDev\BugHub\Support;

use Illuminate\Support\Facades\Cache;

/** The hub's parts for this project and its own labels (statuses, parts, apps, priorities), cached a few minutes. */
class Meta
{
    public static function get(): array
    {
        if (! config('bughub.hub_url') || ! config('bughub.project')) {
            return [];
        }

        return Cache::remember('bughub.meta.' . config('bughub.project'), (int) config('bughub.page.meta_ttl', 300), function () {
            try {
                return app(HubClient::class)->get('meta')['data'] ?? [];
            } catch (\Throwable) {
                return [];
            }
        });
    }

    public static function parts(): array
    {
        return array_values(self::get()['parts'] ?? []);
    }

    /** The hub's label for a value in the current language, or null when the hub did not send one. */
    public static function label(string $group, $value): ?string
    {
        $loc = app()->getLocale() === 'ar' ? 'ar' : 'en';
        $v = self::get()['labels'][$loc][$group][strtolower((string) $value)] ?? null;

        return is_string($v) && $v !== '' ? $v : null;
    }
}
