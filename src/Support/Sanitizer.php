<?php

namespace AmirGaberDev\BugHub\Support;

/** Removes secrets from anything leaving the server: by key, and as `key=value` inside strings. */
class Sanitizer
{
    public const SECRET_KEYS = ['authorization', 'token', 'access_token', 'refresh_token', 'password', 'password_confirmation', 'code', 'otp', 'x-api-key', 'api_key', 'device_token', 'fcm_token', 'secret', 'server_key'];

    /** Paths that take a one-time code or sign someone in: only there is a `code` a secret. */
    public const AUTH_PATHS = '#(otp|verif|login|log-in|sign-?in|sign-?up|register|auth|password|passcode|2fa|mfa|confirm)#i';

    public static function isAuthPath(string $path): bool
    {
        return preg_match(self::AUTH_PATHS, $path) === 1;
    }

    /**
     * @param bool $codeIsSecret false for what is not sent to a sign-in or one-time-code endpoint (a response, a coupon
     *                           request): there `code` is a validation field or an error code, which the AI needs.
     *                           True by default: logs and anything else of unknown origin stay as cautious as before.
     */
    public static function clean(mixed $value, ?string $key = null, bool $codeIsSecret = true): mixed
    {
        $k = $key !== null ? strtolower($key) : null;
        if ($k !== null && in_array($k, self::SECRET_KEYS, true) && ($k !== 'code' || $codeIsSecret) && ! is_bool($value) && $value !== null) {
            return '[removed]';
        }
        if (is_array($value)) {
            $out = [];
            foreach (array_slice($value, 0, 200, true) as $ck => $v) {
                $out[$ck] = self::clean($v, is_string($ck) ? $ck : null, $codeIsSecret);
            }

            return $out;
        }
        if (is_string($value)) {
            $secret = $codeIsSecret ? self::SECRET_KEYS : array_values(array_diff(self::SECRET_KEYS, ['code']));
            $keys = implode('|', array_map('preg_quote', $secret));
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
