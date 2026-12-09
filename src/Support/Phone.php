<?php

namespace AmirGaberDev\BugHub\Support;

class Phone
{
    /** Digits only, no leading zeros. */
    public static function digits(?string $phone): string
    {
        return ltrim(preg_replace('/\D+/', '', (string) $phone), '0');
    }

    /** The tail of a number used to match it whatever the country code or the leading zero (9 digits). */
    public static function tail(?string $phone): string
    {
        $d = self::digits($phone);

        return strlen($d) >= 8 ? substr($d, -9) : '';
    }

    public static function mask(?string $phone): ?string
    {
        $d = preg_replace('/\D+/', '', (string) $phone);
        if ($d === '') {
            return null;
        }

        return strlen($d) <= 4 ? str_repeat('*', strlen($d)) : str_repeat('*', strlen($d) - 4) . substr($d, -4);
    }
}
