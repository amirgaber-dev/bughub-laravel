<?php

namespace AmirGaberDev\BugHub\Support;

/** Removes secrets from anything leaving the server: by key, and as `key=value` inside strings (see Secrets for the names). */
class Sanitizer
{
    /** Paths that take a one-time code or sign someone in: only there is a `code` a secret. */
    public const AUTH_PATHS = '#(otp|verif|login|log-in|sign-?in|sign-?up|register|auth|password|passcode|2fa|mfa|confirm)#i';

    public static function isAuthPath(string $path): bool
    {
        return preg_match(self::AUTH_PATHS, $path) === 1;
    }

    /**
     * @param bool|null $codeIsSecret false for what is not sent to a sign-in or one-time-code endpoint (a response, a
     *                                coupon request): there `code` is a validation field or an error code, which the AI
     *                                needs. True for what is. Null by default, for logs and anything else of unknown
     *                                origin: a `code` goes unless it looks like an error's (`code: 500`).
     */
    public static function clean(mixed $value, ?string $key = null, ?bool $codeIsSecret = null): mixed
    {
        if ($key !== null && Secrets::hides($key, $value, $codeIsSecret)) {
            return Secrets::REMOVED;
        }
        if (is_array($value)) {
            $out = [];
            foreach (array_slice($value, 0, 200, true) as $ck => $v) {
                $out[$ck] = self::clean($v, is_string($ck) ? $ck : null, $codeIsSecret);
            }

            return $out;
        }

        return is_string($value) ? mb_substr(Secrets::text($value, $codeIsSecret), 0, 64 * 1024) : $value;
    }

    /** Phone numbers (9 to 15 digits in a row, a leading + kept out of the way) become `******1234`, like the reporter's. */
    public static function maskPhones(string $text): string
    {
        return preg_replace_callback('/(?<![\d.])\+?\d{9,15}(?![\d.])/', fn ($m) => Phone::mask($m[0]), $text);
    }
}
