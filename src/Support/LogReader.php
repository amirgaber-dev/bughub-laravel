<?php

namespace AmirGaberDev\BugHub\Support;

use Carbon\Carbon;

/**
 * Entries of laravel*.log from the last minutes that mention the account (phone, `<type>_id`) or an id a provider
 * named (a trip). Reads only the end of the newest files: daily and single files alike.
 */
class LogReader
{
    /**
     * @param Account[]  $accounts
     * @param string[]   $phones
     * @param array      $ids      [[kind, id], …]
     */
    public function read(array $accounts, array $phones, array $ids = [], int $minutesAgo = 0): ?string
    {
        $cfg = config('bughub.logs');
        $patterns = [];
        foreach ($phones as $phone) {
            if ($tail = Phone::tail($phone)) {
                $patterns[] = preg_quote($tail, '/');
            }
        }
        foreach ($accounts as $account) {
            if (! $account) {
                continue;
            }
            $id = preg_quote((string) $account->id, '/');
            $type = preg_quote($account->type, '/');
            $patterns[] = $type . '_id["\']?\s*(?:=>|:|=)\s*["\']?' . $id . '\b';
            $patterns[] = $type . '[\s#:\/]+' . $id . '\b';
        }
        foreach ($ids as [$kind, $id]) {
            $k = preg_quote((string) $kind, '/');
            $patterns[] = $k . '(?:_id|s)?["\']?\s*(?:=>|:|=|#|\/)\s*["\']?' . preg_quote((string) $id, '/') . '\b';
        }
        if (! $patterns) {
            return null;
        }
        $regex = '/' . implode('|', $patterns) . '/i';
        $since = now()->subMinutes((int) $cfg['minutes'] + $minutesAgo);
        $tail = $minutesAgo >= 15 ? (int) $cfg['tail_bytes'] * 4 : (int) $cfg['tail_bytes'];

        $files = collect(glob($cfg['glob']) ?: [])
            ->filter(fn ($f) => is_file($f) && filemtime($f) >= $since->getTimestamp())
            ->sortByDesc(fn ($f) => filemtime($f))->take((int) $cfg['files'])->reverse();

        $found = [];
        foreach ($files as $file) {
            foreach ($this->entries($file, $tail) as [$time, $entry]) {
                if ($time->lt($since) || ! preg_match($regex, $entry)) {
                    continue;
                }
                $found[] = mb_substr($entry, 0, 4000);
            }
        }
        if (! $found) {
            return null;
        }
        $found = array_slice($found, -($minutesAgo >= 15 ? (int) $cfg['max_entries'] * 2 : (int) $cfg['max_entries']));
        $text = Sanitizer::maskPhones(Sanitizer::clean(implode("\n", $found)));

        return strlen($text) > (int) $cfg['max_bytes'] ? substr($text, -(int) $cfg['max_bytes']) : $text;
    }

    /** @return iterable<array{0: Carbon, 1: string}> */
    public function entries(string $file, int $tail): iterable
    {
        $size = filesize($file);
        $fh = fopen($file, 'rb');
        if (! $fh) {
            return;
        }
        if ($size > $tail) {
            fseek($fh, $size - $tail);
            fgets($fh); // the cut line
        }
        $tz = config('app.timezone');
        $time = null;
        $buffer = '';
        while (($line = fgets($fh)) !== false) {
            if (preg_match('/^\[(\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2})[^\]]*\]/', $line, $m)) {
                if ($time) {
                    yield [$time, rtrim($buffer)];
                }
                try {
                    $time = Carbon::parse($m[1], $tz);
                } catch (\Throwable) {
                    $time = null;
                }
                $buffer = $line;
            } elseif ($time) {
                $buffer .= $line;
            }
        }
        if ($time) {
            yield [$time, rtrim($buffer)];
        }
        fclose($fh);
    }
}
