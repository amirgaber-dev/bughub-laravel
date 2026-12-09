<?php

namespace AmirGaberDev\BugHub\Support;

use Carbon\Carbon;

/**
 * Entries of laravel*.log from the last minutes that mention the account (phone, `<type>_id`) or an id a provider
 * named (a trip). Reads only the end of the newest files: daily and single files alike.
 */
class LogReader
{
    public const MAX_FRAMES = 40;

    /**
     * The matching entries as one text (what `server_logs` carries).
     *
     * @param Account[]  $accounts
     * @param string[]   $phones
     * @param array      $ids      [[kind, id], …]
     * @param string[]   $traceIds trace ids (`bughub_trace` in the entry's context) that make an entry match too
     */
    public function read(array $accounts, array $phones, array $ids = [], int $minutesAgo = 0, array $traceIds = []): ?string
    {
        $found = $this->matching($accounts, $phones, $ids, $minutesAgo, $traceIds);
        if (! $found) {
            return null;
        }
        $cfg = config('bughub.logs');
        $text = Sanitizer::maskPhones(Sanitizer::clean(implode("\n", array_column($found, 1))));

        return strlen($text) > (int) $cfg['max_bytes'] ? substr($text, -(int) $cfg['max_bytes']) : $text;
    }

    /**
     * The same entries one by one: `{at, level, message, context?, stack_trace?, trace_id?}`. The stack trace is cut
     * to 40 frames; `trace_id` is the `bughub_trace` of the entry's context, when it has one.
     *
     * @return array<int, array<string, mixed>>
     */
    public function readEntries(array $accounts, array $phones, array $ids = [], int $minutesAgo = 0, array $traceIds = []): array
    {
        $out = [];
        $bytes = 0;
        $max = (int) config('bughub.logs.max_bytes');
        foreach (array_reverse($this->matching($accounts, $phones, $ids, $minutesAgo, $traceIds)) as [$time, $entry]) {
            $parsed = $this->parse($time, $entry);
            $bytes += strlen(json_encode($parsed, JSON_UNESCAPED_UNICODE) ?: '');
            if ($bytes > $max && $out) {
                break;
            }
            $out[] = $parsed;
        }

        return Sanitizer::clean(array_reverse($out));
    }

    /** @return array<int, array{0: Carbon, 1: string}> */
    private function matching(array $accounts, array $phones, array $ids, int $minutesAgo, array $traceIds): array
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
        foreach (array_slice($traceIds, 0, 50) as $trace) {
            if (is_string($trace) && ($trace = RequestRecorder::cleanTraceId($trace)) !== null) {
                $patterns[] = 'bughub_trace["\']?\s*(?:=>|:|=)\s*["\']?' . preg_quote($trace, '/') . '(?![A-Za-z0-9._-])';
            }
        }
        if (! $patterns) {
            return [];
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
                $found[] = [$time, mb_substr($this->cutFrames($entry), 0, 8000)];
            }
        }

        return array_slice($found, -($minutesAgo >= 15 ? (int) $cfg['max_entries'] * 2 : (int) $cfg['max_entries']));
    }

    /** The first 40 stack frames (`#0 …`) of an entry stay; the rest is counted. */
    public function cutFrames(string $entry): string
    {
        $lines = explode("\n", $entry);
        $out = [];
        $frames = $dropped = 0;
        foreach ($lines as $line) {
            if (preg_match('/^#\d+ /', $line)) {
                if (++$frames > self::MAX_FRAMES) {
                    $dropped++;

                    continue;
                }
            }
            $out[] = $line;
        }
        if ($dropped) {
            $out[] = "... {$dropped} more frames";
        }

        return implode("\n", $out);
    }

    /** @return array<string, mixed> */
    private function parse(Carbon $time, string $entry): array
    {
        $trace = null;
        if (preg_match('/bughub_trace["\']?\s*(?:=>|:|=)\s*["\']?([A-Za-z0-9._-]{1,80})/', $entry, $m)) {
            $trace = $m[1];
        }
        $lines = explode("\n", $entry);
        $head = array_shift($lines);
        $level = null;
        if (preg_match('/^\[[^\]]*\]\s+[\w-]+\.(\w+):\s?(.*)$/s', $head, $m)) {
            [$level, $head] = [strtolower($m[1]), $m[2]];
        }
        $frames = [];
        $body = [];
        foreach ($lines as $line) {
            if (preg_match('/^#\d+ /', $line)) {
                $frames[] = $line;
            } elseif (! $frames && trim($line) !== '[stacktrace]') {
                $body[] = $line;
            } elseif (! preg_match('/^(#\d+ |\.\.\. \d+ more frames)/', $line) && trim($line) !== '[stacktrace]') {
                $body[] = $line;
            }
        }
        $context = null;
        // `message {"k":"v"} []`: the context is the JSON object that ends the first line
        if (preg_match('/^(.*?)\s+(\{.*\})(?:\s+\[\])?\s*$/', $head, $m) && is_array($ctx = json_decode($m[2], true))) {
            [$head, $context] = [$m[1], $ctx];
        }
        $message = trim(implode("\n", array_merge([$head], $body)));

        return array_filter([
            'at'          => $time->toIso8601String(),
            'level'       => $level,
            'message'     => mb_substr($message, 0, 2000),
            'context'     => $context ?: null,
            'stack_trace' => $frames ?: null,
            'trace_id'    => $trace,
        ], fn ($v) => $v !== null);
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
