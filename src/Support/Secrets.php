<?php

namespace AmirGaberDev\BugHub\Support;

/**
 * What is a secret, by the name of what holds it: the same names as in every SDK (Android, iOS, web, Flutter), in the
 * hub and in its Laravel agent, whose copies of this class are the same. A value goes whatever it is: a text, a number,
 * a list or an object. `tests/Fixtures/secrets.json` lists the names.
 *
 * A field called just `code` may be one a person types or an error's, so whoever calls says which (`$code`): true, it
 * was sent to sign in (a secret); false, it was not; null, unknown: a secret unless it looks like an error's.
 */
final class Secrets
{
    public const REMOVED = '[removed]';

    private const NAME = '~token|secret|pass(?!eng|age|iv|ed)|otp|authorization|(?:api|server|private)[_-]?key|x-project-key|card_?number|pin_?code~i';

    private const CODE = '~(?:verif\w*|activation|sms|reset|confirm\w*|login|auth)[\s_-]?code~i';

    /** In an address more names are. */
    private const IN_URL = '~token|key|secret|password|pass|auth|code|otp|sig~i';

    /** Whole words only: `pin` is a secret, `shipping` is not. */
    private const WORDS = ['pin', 'pins', 'cvv', 'cvc', 'cvv2', 'mpin', 'tpin'];

    /** Whether a field with this name holds a secret (`code` aside). */
    public static function isSecret(string $key, bool $inUrl = false): bool
    {
        if (preg_match(self::NAME, $key) || preg_match(self::CODE, $key) || ($inUrl && strtolower($key) !== 'code' && preg_match(self::IN_URL, $key))) {
            return true;
        }
        $words = preg_split('~[^a-z0-9]+~', strtolower(preg_replace('~([a-z0-9])([A-Z])~', '$1 $2', $key)));

        return array_intersect($words, self::WORDS) !== [];
    }

    /** Whether a field's value goes. A flag (`fcm_token: true`), nothing, and a validation error's sentences stay. */
    public static function hides(string $key, mixed $value, ?bool $code = null): bool
    {
        if ($value === null || is_bool($value) || self::isSentences($value)) {
            return false;
        }
        if (strtolower($key) === 'code') {
            return $code ?? ! (is_scalar($value) && self::isErrorCode((string) $value));
        }

        return self::isSecret($key);
    }

    /** A text without its secrets: JSON (a cut one too) and a form by their keys, anything else as `key=value`. */
    public static function text(string $text, ?bool $code = null): string
    {
        if (preg_match('~^\s*[\[{][\s\[{]*"~', $text)) {
            $json = self::json($text, $code);

            return json_decode($text) !== null ? $json : self::pairs($json, $code);
        }

        return self::form($text, $code) ?? self::pairs($text, $code);
    }

    /** @return array<int, string> a query's placeholder => the lowercase column it is compared with, assigned or inserted into */
    public static function columns(string $sql): array
    {
        $map = [];
        // `col = ?`, `col like ?`, `col in (?, ?)`, `set col = ?`
        if (preg_match_all('/[`"\[]?([A-Za-z0-9_]+)[`"\]]?\s*(?:=|<>|!=|<=|>=|<|>|not\s+like|like|not\s+in|in)\s*\(?\s*\?/i', $sql, $m, PREG_OFFSET_CAPTURE)) {
            foreach ($m[0] as $k => [$text, $offset]) {
                $index = substr_count($sql, '?', 0, $offset);
                $name = strtolower($m[1][$k][0]);
                $map[$index] = $name;
                // `in (?, ?, ?)`: the rest of the list is the same column
                $rest = substr($sql, $offset + strlen($text));
                if (preg_match('/\bin\s*\(\s*\?$/i', $text) && preg_match('/^((?:\s*,\s*\?)*)/', $rest, $list)) {
                    for ($j = 1, $n = substr_count($list[1], '?'); $j <= $n; $j++) {
                        $map[$index + $j] = $name;
                    }
                }
            }
        }
        // `insert into t (a, b) values (?, ?), (?, ?)`
        if (preg_match('/insert\s+(?:ignore\s+)?into\s+\S+\s*\(([^)]*)\)\s*values\s*(.*)$/is', $sql, $m, PREG_OFFSET_CAPTURE)) {
            $cols = array_map(fn ($c) => strtolower(trim($c, " `\"[]")), explode(',', $m[1][0]));
            $start = substr_count($sql, '?', 0, $m[2][1]);
            $n = substr_count($m[2][0], '?');
            for ($i = 0; $i < $n; $i++) {
                $map[$start + $i] = $cols[$i % max(1, count($cols))];
            }
        }

        return $map;
    }

    /** `500`, `-1001`, `OTP_INVALID`: not what a person types to sign in. */
    private static function isErrorCode(string $value): bool
    {
        return preg_match('~^(?:-\d+|\d{1,3}|[A-Za-z]+(?:[_-][A-Za-z]+)+)$~', $value) === 1;
    }

    /** A validation error's (`"password": ["It is too short."]`), which say nothing that is secret. */
    private static function isSentences(mixed $value): bool
    {
        if (! is_array($value) || ! $value || array_values($value) !== $value) {
            return false;
        }
        foreach ($value as $line) {
            if (! is_string($line) || ! str_contains(trim($line), ' ')) {
                return false;
            }
        }

        return true;
    }

    /* --------------------------------------------------------------------------------------------- JSON */

    /** JSON by its keys, and as it was written otherwise: a whole value is skipped, whatever is in it, cut or not. */
    private static function json(string $s, ?bool $code): string
    {
        $out = '';
        $i = 0;
        $n = strlen($s);
        while ($i < $n) {
            $plain = strcspn($s, '"', $i);
            $out .= substr($s, $i, $plain);
            $i += $plain;
            if ($i >= $n) {
                break;
            }
            if (($end = self::closing($s, $i)) === null) {
                return $out . self::pairs(substr($s, $i), $code);   // cut before its quote
            }
            $token = substr($s, $i, $end - $i);
            $next = $end + strspn($s, " \t\r\n", $end);
            if ($next >= $n || $s[$next] !== ':') {
                $out .= self::jsonText($token, $code);
                $i = $end;

                continue;
            }
            $value = $next + 1 + strspn($s, " \t\r\n", $next + 1);
            $out .= substr($s, $i, $value - $i);
            $i = $value;
            $key = json_decode($token);
            $key = is_string($key) ? $key : trim($token, '"');
            // true, false and null say nothing
            if ($value >= $n || str_contains('tfn', $s[$value]) || ! (strtolower($key) === 'code' ? $code !== false : self::isSecret($key))) {
                continue;
            }
            $after = self::afterValue($s, $value);
            $raw = rtrim(substr($s, $value, $after - $value));
            if (self::hides($key, json_decode($raw, true) ?? $raw, $code)) {
                $out .= '"' . self::REMOVED . '"';
                $i = $value + strlen($raw);
            }
        }

        return $out;
    }

    /** A JSON text, quotes and all: what is written in it may say a secret too, or be JSON itself. */
    private static function jsonText(string $token, ?bool $code): string
    {
        $text = json_decode($token);
        if (! is_string($text)) {
            return '"' . self::pairs(substr($token, 1, -1), $code) . '"';
        }
        $clean = self::text($text, $code);

        return $clean === $text ? $token : (string) json_encode($clean, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /** Past the quote that closes the one at `$from`; null when it was cut before it. */
    private static function closing(string $s, int $from): ?int
    {
        for ($at = $from + 1, $n = strlen($s); $at < $n; $at += 2) {
            $at += strcspn($s, '"\\', $at);
            if ($at < $n && $s[$at] === '"') {
                return $at + 1;
            }
        }

        return null;
    }

    /** Where the JSON value that starts at `$from` ends. */
    private static function afterValue(string $s, int $from): int
    {
        $depth = 0;
        for ($at = $from, $n = strlen($s); $at < $n; $at++) {
            $at += strcspn($s, '"{}[],', $at);
            if ($at >= $n) {
                break;
            }
            if ($s[$at] === '"') {
                $at = self::closing($s, $at) ?? $n;
                if ($depth === 0) {
                    return $at;
                }
                $at--;
            } elseif ($s[$at] === '{' || $s[$at] === '[') {
                $depth++;
            } elseif ($depth === 0) {
                return $at;
            } elseif ($s[$at] !== ',' && --$depth === 0) {
                return $at + 1;
            }
        }

        return $n;
    }

    /* ------------------------------------------------------------------------------------- forms and texts */

    /** `a=1&user%5Bpin%5D=2`: null when it is not one. */
    private static function form(string $text, ?bool $code): ?string
    {
        if ($text === '' || strcspn($text, " \t\r\n") < strlen($text)) {
            return null;
        }
        $out = [];
        foreach (explode('&', $text) as $part) {
            if (! preg_match('~^([\w.%\-\[\]+]++)=~', $part, $m)) {
                return null;
            }
            $value = rawurldecode(substr($part, strlen($m[0])));
            $out[] = self::hides(rawurldecode($m[1]), $value, $code) ? $m[0] . self::REMOVED : self::pairs($part, $code);
        }

        return implode('&', $out);
    }

    /** `key=value`, `key: value`, `"key" => "value"`, `\"key\":1234` in a text. */
    private const PAIR = '~(?<![\w.%\-\[\]])([\w.%\-\[\]]++)(\\\\*["\'`]?\]?\s*(?:={1,3}>?|:(?!:))\s*)~';

    /** Names whose value a text hides whatever it is; another secret's, only when it has a digit (`OtpScreen: opened`). */
    private const ENDINGS = '~(?:authorization|token|password|password_confirmation|otp|api-key|api_key|secret|server_key)$~i';

    private static function pairs(string $s, ?bool $code): string
    {
        $out = '';
        $done = 0;
        preg_match_all(self::PAIR, $s, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($matches as [[$pair, $at], [$key], [$separator]]) {
            $start = $at + strlen($pair);
            if ($at < $done || ! self::isPair($s, $at, rawurldecode($key), $separator, $start, $end, $code)) {
                continue;
            }
            // its quotes stay
            $value = substr($s, $start, $end - $start);
            $quote = preg_match('~^\\\\*["\']~', $value, $m) ? $m[0] : '';
            $out .= substr($s, $done, $start - $done) . $quote . self::REMOVED . ($quote !== '' && strlen($value) >= 2 * strlen($quote) && str_ends_with($value, $quote) ? $quote : '');
            $done = $end;
        }
        $out .= substr($s, $done);
        $out = preg_replace('~\bBearer\s+[A-Za-z0-9._\~+/|-]+=*~', 'Bearer ' . self::REMOVED, $out);

        return preg_replace('~\b(Bearer|Basic)(\s+)(?=[A-Za-z0-9._\~+/|-]*[0-9=])[A-Za-z0-9._\~+/|-]{6,}=*~i', '$1$2' . self::REMOVED, $out);
    }

    /** Whether what is written at `$start` is a secret's value; `$end` is where it ends. */
    private static function isPair(string $s, int $at, string $key, string $separator, int $start, ?int &$end, ?bool $code): bool
    {
        $dot = strrpos($key, '.');
        $name = $dot === false ? $key : substr($key, $dot + 1);     // `user.pin`, not `PasswordReset.php:12`
        $inUrl = $at > 0 && ($s[$at - 1] === '?' || $s[$at - 1] === '&') && str_contains($separator, '=')
            && preg_match('~\?[^\s"\'<>]*$~', substr($s, max(0, $at - 2000), min($at, 2000)));
        $isCode = strtolower(trim($name, '[]')) === 'code';
        $isSecret = $isCode || self::isSecret($name, (bool) $inUrl);
        if (! $isSecret || ($isCode && $code === false && strspn($s, '[{', $start, 1)) || ($end = self::valueEnd($s, $start)) === $start) {
            return false;
        }
        $value = substr($s, $start, $end - $start);
        if (str_contains($value, self::REMOVED) || preg_match('~^(?:\?|:\w+)[),;]*$~', $value)) {
            return false;   // removed already, or a query's placeholder
        }
        $bare = trim($value, "\\\"'`)].;");
        if ($value[0] === '[' && self::isSentences(json_decode($value, true))) {
            return false;
        }
        if ($isCode) {
            $before = substr($s, max(0, $at - 60), min($at, 60));
            $error = preg_match('~(?:error|status|exit|http|response|state|errno)[\s_-]*$|(?:Exception|Error)\w*\(\s*$|Domain=[\w.]+\s$~i', $before);

            return $code === true || (! $error && ! self::isErrorCode($bare) && ($code === null || preg_match('~^\d{4,8}$~', $bare)));
        }
        if ($inUrl && ! self::isSecret($name)) {
            return ! (str_ends_with(strtolower($name), 'code') && self::isErrorCode($bare));
        }
        if (! str_contains($separator, '=') && ! preg_match('~["\'`]~', $separator)) {
            // `TokenException: …`, `OtpScreen: opened`
            return ! preg_match('~(?:Exception|Error)$~', $name) && (preg_match(self::ENDINGS, $name) || preg_match('~\d~', $value));
        }

        return true;
    }

    /** Where a text's value that starts at `$from` ends: a quoted one at its quote (or the end, when it was cut), a list at its bracket, any other at the next separator. */
    private static function valueEnd(string $s, int $from): int
    {
        $n = strlen($s);
        $i = $from + strspn($s, '\\', $from);
        if ($i > $from && $i < $n && ($s[$i] === '"' || $s[$i] === "'")) {
            $end = $i + 1 < $n ? strpos($s, $s[$i], $i + 1) : false;

            return $end === false ? $n : $end + 1;
        }
        if ($from >= $n) {
            return $from;
        }
        if ($s[$from] === '"') {
            return self::closing($s, $from) ?? $n;
        }
        if ($s[$from] === "'" && ($end = strpos($s, "'", $from + 1)) !== false) {
            return $end + 1;
        }
        if ($s[$from] === '[' || $s[$from] === '{') {
            return $from + self::afterValue(substr($s, $from, 2000), 0);
        }
        // a card's number, in groups
        if (preg_match('~\G\d{4}[ -]?(?:\d{2,6}[ -]?){2,4}(?!\d)~', $s, $m, 0, $from)) {
            return $from + strlen(rtrim($m[0], ' -'));
        }
        $i = $from + (preg_match('~\G(?:Bearer|Basic)\s+~i', $s, $m, 0, $from) ? strlen($m[0]) : 0);

        // a backslash here is one that keeps a quote: what is after it is not the value
        return $i + strcspn($s, "\\ \t\r\n&\"',}", $i);
    }
}
