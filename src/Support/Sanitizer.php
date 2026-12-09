<?php

namespace AmirGaberDev\BugHub\Support;

/** Removes secrets from anything leaving the server: by key, and as `key=value` inside strings. */
class Sanitizer
{
    public const SECRET_KEYS = ['authorization', 'token', 'access_token', 'refresh_token', 'password', 'password_confirmation', 'code', 'otp', 'x-api-key', 'api_key', 'device_token', 'fcm_token', 'secret', 'server_key'];

    public static function clean(mixed $value, ?string $key = null): mixed
    {
        if ($key !== null && in_array(strtolower($key), self::SECRET_KEYS, true) && ! is_bool($value) && $value !== null) {
            return '[removed]';
        }
        if (is_array($value)) {
            $out = [];
            foreach (array_slice($value, 0, 200, true) as $k => $v) {
                $out[$k] = self::clean($v, is_string($k) ? $k : null);
            }

            return $out;
        }
        if (is_string($value)) {
            $keys = implode('|', array_map('preg_quote', self::SECRET_KEYS));
            // the whole value goes: a quoted one up to its closing quote (spaces and a «Bearer » prefix included),
            // an unquoted one up to the next separator
            $value = preg_replace('/((?:' . $keys . ')\\\\?["\']?\s*(?:=>|[=:])\s*)(?:\\\\"(?:(?!\\\\").)*\\\\"|"(?:[^"\\\\]|\\\\.)*"|\'[^\']*\'|(?:Bearer|Basic)\s+[^&"\'\s,}]+|[^&"\'\s,}]+)/i', '$1[removed]', $value);
            $value = preg_replace('/Bearer\s+[A-Za-z0-9\-\._~\+\/|]+=*/', 'Bearer [removed]', $value);

            return mb_substr($value, 0, 64 * 1024);
        }

        return $value;
    }

    /** Phone numbers (9 to 15 digits in a row, a leading + kept out of the way) become `******1234`, like the reporter's. */
    public static function maskPhones(string $text): string
    {
        return preg_replace_callback('/(?<![\d.])\+?\d{9,15}(?![\d.])/', fn ($m) => Phone::mask($m[0]), $text);
    }
}
