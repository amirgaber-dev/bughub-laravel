<?php

namespace AmirGaberDev\BugHub\Support;

use RuntimeException;

/**
 * Changes values in a published config file (`return [...]`) and nothing else in it: its comments, its own lines and its
 * env() calls stay. Read with PHP's own tokenizer, never with a pattern.
 */
class ConfigFile
{
    /** @param array<string, string> $set dotted key => the PHP expression to put there */
    public static function set(string $code, array $set): string
    {
        foreach ($set as $key => $expression) {
            $code = self::one($code, explode('.', $key), $expression);
        }

        return $code;
    }

    /** The PHP a value is written with (`false`, `env('X')`), or null when the key is not in the file. */
    public static function source(string $code, string $key): ?string
    {
        $tokens = token_get_all($code, TOKEN_PARSE);
        $at = null;
        foreach ($tokens as $i => $t) {
            if (is_array($t) && $t[0] === T_RETURN) {
                $at = $i + 1;
                break;
            }
        }
        $to = null;
        foreach (explode('.', $key) as $name) {
            $open = $at === null ? null : self::opening($tokens, $at);
            [$at, $to] = $open === null ? [null, null] : (self::entries($tokens, $open)[$name] ?? [null, null]);
        }
        if ($at === null) {
            return null;
        }
        $start = self::offset($tokens, $at);

        return substr($code, $start, self::offset($tokens, $to + 1) - $start);
    }

    private static function one(string $code, array $path, string $expression): string
    {
        $tokens = token_get_all($code, TOKEN_PARSE);
        $open = null;
        foreach ($tokens as $i => $t) {
            if (is_array($t) && $t[0] === T_RETURN) {
                $open = self::opening($tokens, $i + 1);
                break;
            }
        }
        $key = end($path);
        foreach ($path as $depth => $name) {
            if ($open === null) {
                throw new RuntimeException('not a plain array at «' . implode('.', array_slice($path, 0, $depth)) . '»');
            }
            $entry = self::entries($tokens, $open)[$name] ?? null;
            if ($entry === null) {
                // the key, and any section above it that is not there either, first in this array
                $rest = array_slice($path, $depth + 1);
                $value = $expression;
                foreach (array_reverse($rest) as $k) {
                    $value = '[' . var_export($k, true) . " => {$value}]";
                }
                $indent = str_repeat('    ', $depth + 1);
                $at = self::offset($tokens, $open + 1);

                return substr($code, 0, $at) . "\n{$indent}" . var_export($name, true) . " => {$value}," . substr($code, $at);
            }
            [$from, $to] = $entry;
            if ($name === $key && $depth === count($path) - 1) {
                $start = self::offset($tokens, $from);

                return substr($code, 0, $start) . $expression . substr($code, self::offset($tokens, $to + 1));
            }
            $open = self::opening($tokens, $from);
        }

        return $code;
    }

    /** The index of the `[` a value starts with (`[…]` or `array(…)`), or null. */
    private static function opening(array $tokens, int $i): ?int
    {
        $i = self::skip($tokens, $i);
        if (is_array($tokens[$i] ?? null) && $tokens[$i][0] === T_ARRAY) {
            $i = self::skip($tokens, $i + 1);

            return ($tokens[$i] ?? null) === '(' ? $i : null;
        }

        return ($tokens[$i] ?? null) === '[' ? $i : null;
    }

    private static function skip(array $tokens, int $i): int
    {
        while (is_array($tokens[$i] ?? null) && in_array($tokens[$i][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
            $i++;
        }

        return $i;
    }

    /** @return array<string, array{int, int}> the array's string keys => the first and the last token of each one's value */
    private static function entries(array $tokens, int $open): array
    {
        $out = [];
        $depth = 0;
        $key = $from = $last = $string = null;
        for ($i = $open + 1, $n = count($tokens); $i < $n; $i++) {
            $t = $tokens[$i];
            $text = is_array($t) ? $t[1] : $t;
            $id = is_array($t) ? $t[0] : null;
            if (in_array($id, [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $closes = $id === null && in_array($text, [']', ')', '}'], true);
            if ($depth === 0 && ($closes || $text === ',')) {
                if ($key !== null && $from !== null) {
                    $out[$key] = [$from, $last];
                }
                $key = $from = $last = $string = null;
                if ($closes) {
                    break;
                }
                continue;
            }
            if ($depth === 0 && $id === T_DOUBLE_ARROW && $key === null && $from === null) {
                $key = $string;
                $from = $key === null ? null : self::skip($tokens, $i + 1);
                continue;
            }
            if ($depth === 0 && $key === null) {
                $string = $id === T_CONSTANT_ENCAPSED_STRING ? stripslashes(substr($text, 1, -1)) : null;
            }
            if (in_array($text, ['[', '(', '{', '${', '#['], true) || $id === T_CURLY_OPEN) {
                $depth++;
            } elseif ($closes) {
                $depth--;
            }
            $last = $i;
        }

        return $out;
    }

    private static function offset(array $tokens, int $index): int
    {
        $at = 0;
        for ($i = 0; $i < $index; $i++) {
            $at += strlen(is_array($tokens[$i]) ? $tokens[$i][1] : $tokens[$i]);
        }

        return $at;
    }
}
