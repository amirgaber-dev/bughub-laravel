<?php

namespace AmirGaberDev\BugHub\Support;

use Throwable;

/**
 * How much the exception reporter may send. Its state is a small file, not the cache: the cache or the database may be
 * what is failing. Each error goes out a few times a minute and all of them together a few dozen; what is held back is
 * counted and goes with that error's next one. While the hub is down (or the project's switch is off) nothing is tried.
 */
class ExceptionGate
{
    private const WINDOW = 60;

    private const PER_KEY = 5;

    private const KEYS = 200;

    /** How many times this error happened since it was last sent, or 0: not now. */
    public static function pass(string $key): int
    {
        return (int) self::locked(function (array &$s) use ($key) {
            $now = time();
            $k = $s['keys'][$key] ?? ['at' => $now, 'n' => 0, 'held' => 0];
            $all = $s['all'] ?? ['at' => $now, 'n' => 0];
            if ($now - $k['at'] >= self::WINDOW) {
                $k = ['at' => $now, 'n' => 0, 'held' => $k['held']];
            }
            if ($now - $all['at'] >= self::WINDOW) {
                $all = ['at' => $now, 'n' => 0];
            }
            $ok = $now >= ($s['off'] ?? 0) && $k['n'] < self::PER_KEY && $all['n'] < (int) config('bughub.exceptions.per_minute', 30);
            $count = $ok ? 1 + $k['held'] : 0;
            $k = $ok ? ['at' => $k['at'], 'n' => $k['n'] + 1, 'held' => 0] : ['at' => $k['at'], 'n' => $k['n'], 'held' => min(1000, $k['held'] + 1)];
            $ok && $all['n']++;
            unset($s['keys'][$key]);
            $s['keys'] = array_slice(($s['keys'] ?? []) + [$key => $k], -self::KEYS, null, true);
            $s['all'] = $all;

            return $count;
        });
    }

    /** Nothing more for a while. */
    public static function pause(int $seconds): void
    {
        self::locked(function (array &$s) use ($seconds) {
            $s['off'] = time() + $seconds;
        });
    }

    private static function locked(callable $fn): mixed
    {
        $file = (string) config('bughub.exceptions.state_file');
        try {
            if (! is_dir(dirname($file))) {
                @mkdir(dirname($file), 0775, true);
            }
            $h = @fopen($file, 'c+');
            // no file, or another process is in it: without a count there is no cap, so nothing is sent
            if (! $h || ! flock($h, LOCK_EX)) {
                return 0;
            }
            $state = json_decode((string) stream_get_contents($h), true);
            $state = is_array($state) ? $state : [];
            $result = $fn($state);
            ftruncate($h, 0);
            rewind($h);
            fwrite($h, (string) json_encode($state));
            fclose($h);

            return $result;
        } catch (Throwable) {
            return 0;
        }
    }
}
