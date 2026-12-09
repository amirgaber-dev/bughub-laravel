<?php

namespace AmirGaberDev\BugHub\Support;

/**
 * The two signatures of the hub contract (headers X-BugHub-Timestamp, X-BugHub-Signature):
 *  - hub → this server (and this server's answer): hex hmac-sha256 of "<timestamp>.<raw body>"
 *  - this server → hub (api/server/v1): hex hmac-sha256 of "<timestamp>.<METHOD>.<path?query>.<raw body>"
 * both with the project's server key.
 */
class Signature
{
    public static function forBody(string $timestamp, string $body, string $key): string
    {
        return hash_hmac('sha256', $timestamp . '.' . $body, $key);
    }

    public static function forRequest(string $timestamp, string $method, string $uri, string $body, string $key): string
    {
        return hash_hmac('sha256', $timestamp . '.' . strtoupper($method) . '.' . $uri . '.' . $body, $key);
    }

    public static function valid(string $timestamp, string $signature, string $body, string $key, int $skew): bool
    {
        return $key !== '' && $signature !== '' && ctype_digit($timestamp) && abs(time() - (int) $timestamp) <= $skew
            && hash_equals(self::forBody($timestamp, $body, $key), $signature);
    }
}
