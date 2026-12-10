<?php

namespace AmirGaberDev\BugHub\Support;

use AmirGaberDev\BugHub\BugHub;
use AmirGaberDev\BugHub\Contracts\ContextProvider;
use AmirGaberDev\BugHub\Models\RequestLog;
use Carbon\Carbon;

/** Builds the answer of POST /bughub/enrich. */
class Enricher
{
    public function __construct(private LogReader $logs)
    {
    }

    public function enrich(array $in): array
    {
        $resolver = BugHub::resolver();
        $phone = isset($in['phone']) ? (string) $in['phone'] : null;
        $otherPhone = isset($in['other_phone']) ? (string) $in['other_phone'] : null;
        $app = $in['app'] ?? null;
        $occurred = $this->time($in['occurred_at'] ?? null);
        $ago = $this->ago($in, $occurred);

        $reporter = $this->safely(fn () => $phone && $resolver ? $resolver->findByPhone($phone, $app) : null);
        $other = $this->safely(fn () => $otherPhone && $resolver ? $resolver->findByPhone($otherPhone, $app, true) : null);

        $ctx = new EnrichContext($reporter, $other, $occurred, $ago, $app, $in['platform'] ?? null, $in);

        $snapshots = [];
        $errors = [];
        foreach ((array) config('bughub.context_providers', []) as $class) {
            /** @var ContextProvider $provider */
            $provider = is_object($class) ? $class : app($class);
            try {
                $snap = $provider->provide($ctx);
                if ($snap !== null) {
                    $snapshots[$provider->name()] = $snap;
                }
            } catch (\Throwable $e) {
                $errors[$provider->name()] = mb_substr($e->getMessage(), 0, 190);
                report($e);
            }
        }

        $traceIds = $this->strings($in['trace_ids'] ?? [], 50);
        $pushIds = $this->strings($in['push_ids'] ?? [], 30);
        [$pushFrom, $pushTo] = $this->pushWindow($in);
        $accounts = array_filter([$reporter, $other]);
        $logs = $this->safely(fn () => $this->logs->read($accounts, [$phone, $otherPhone], $ctx->logIds(), $ago, $traceIds));
        $entries = $this->safely(fn () => $this->logs->readEntries($accounts, [$phone, $otherPhone], $ctx->logIds(), $ago, $traceIds), []);

        $data = [
            'server_logs'    => $logs,
            'server_log_entries' => $entries,
            'happened_ago'   => $ago,
            'account_found'  => (bool) $reporter,
            'reporter_state' => $reporter?->toArray(),
            'pushes'         => $reporter ? $this->safely(fn () => BugHub::recentPushes($reporter, 20, $pushIds, $pushFrom, $pushTo), []) : [],
            'other_party'    => $otherPhone ? [
                'phone'   => Phone::mask($otherPhone),
                'found'   => (bool) $other,
                'account' => $other?->toArray(),
                'pushes'  => $other ? $this->safely(fn () => BugHub::recentPushes($other, 20, [], $pushFrom, $pushTo), []) : [],
            ] : null,
            'snapshots'      => $snapshots,
            'provider_errors' => $errors ?: null,
            'agent'          => ['name' => 'amirgaber-dev/bughub-laravel', 'at' => now()->toIso8601String()],
        ];

        $data = Sanitizer::clean(array_filter($data, fn ($v) => $v !== null && $v !== []));
        // the request log was sanitized when it was written (its bodies are JSON texts the string pass would break)
        if ($requests = $this->safely(fn () => $this->requests($reporter, $traceIds, $ago, $this->time($in['created_at'] ?? null)), [])) {
            $data['server_requests'] = $requests;
        }

        return $data;
    }

    /** @return string[] */
    private function strings(mixed $list, int $max): array
    {
        return array_values(array_slice(array_filter(is_array($list) ? $list : [], fn ($v) => is_string($v) && $v !== '' && strlen($v) <= 80), 0, $max));
    }

    /**
     * The request log rows of the report: by trace id first, then the reporter's rows inside the time window
     * (as the log lines). At most 50, oldest first.
     */
    /**
     * The server side of the report's requests: by trace id first, then the account's requests around the report:
     * up to the moment it was sent (not after: the app goes on polling), and only those of the report's app run
     * (a trace id `install.run-n` of the same `install.run`) or with no trace at all (a client without the SDK).
     */
    private function requests(?Account $reporter, array $traceIds, int $ago, ?Carbon $reportAt = null): array
    {
        if (! config('bughub.request_log.enabled')) {
            return [];
        }
        $rows = $traceIds ? RequestLog::whereIn('trace_id', $traceIds)->orderByDesc('id')->limit(50)->get() : collect();
        if ($reporter && $rows->count() < 50) {
            $to = ($reportAt ?? now())->copy()->addSeconds(5);
            $since = $to->copy()->subMinutes((int) config('bughub.logs.minutes') + $ago);
            $runs = array_values(array_unique(array_filter(array_map(fn ($t) => preg_match('/^([A-Za-z0-9.]+)-\d+$/', $t, $m) ? $m[1] : null, $traceIds))));
            $more = RequestLog::where('account_type', $reporter->type)->where('account_id', (string) $reporter->id)
                ->where('created_at', '>=', $since)->where('created_at', '<=', $to)->whereNotIn('id', $rows->pluck('id')->all())
                ->when($runs, fn ($q) => $q->where(function ($q) use ($runs) {
                    $q->whereNull('trace_id');
                    foreach ($runs as $run) {
                        $q->orWhere('trace_id', 'like', $run . '-%');
                    }
                }))
                ->orderByDesc('id')->limit(50 - $rows->count())->get();
            $rows = $rows->concat($more);
        }

        return $rows->sortBy('id')->values()->map(fn ($r) => array_filter([
            'trace_id'      => $r->trace_id,
            'at'            => $r->created_at?->toIso8601String(),
            'method'        => $r->method,
            'path'          => $r->path,
            'status'        => $r->status,
            'duration_ms'   => $r->duration_ms,
            'request_body'  => $r->request_body,
            'response_body' => $r->response_body,
            'queries'       => $r->queries,
            'exceptions'    => $r->exceptions,
        ], fn ($v) => $v !== null))->all();
    }

    private function ago(array $in, ?Carbon $occurred): int
    {
        if (isset($in['happened_ago']) && is_numeric($in['happened_ago'])) {
            return max(0, min(1440, (int) $in['happened_ago']));
        }
        // the hub did not say: how long before the report (or before now) the moment was
        $at = $this->time($in['created_at'] ?? null) ?? now();

        return $occurred ? max(0, min(1440, (int) round($occurred->diffInSeconds($at, false) / 60))) : 0;
    }

    /**
     * The pushes a report is about: from 10 minutes before its app run started (`app_started_at`, which the hub
     * sends) to the moment it was sent (`created_at`). An older hub sends no run start: the hour before the report.
     * No report time at all: no window (the last pushes, as before).
     *
     * @return array{0: ?Carbon, 1: ?Carbon}
     */
    private function pushWindow(array $in): array
    {
        $to = $this->time($in['created_at'] ?? null);
        if (! $to) {
            return [null, null];
        }
        $started = $this->time($in['app_started_at'] ?? null);
        $from = $started && $started->lessThanOrEqualTo($to) ? $started->copy()->subMinutes(10) : $to->copy()->subHour();

        return [$from, $to->copy()->addSeconds(5)];
    }

    private function time(?string $time): ?Carbon
    {
        if (! $time) {
            return null;
        }
        try {
            return Carbon::parse($time)->setTimezone(config('app.timezone'));
        } catch (\Throwable) {
            return null;
        }
    }

    private function safely(\Closure $fn, mixed $default = null): mixed
    {
        try {
            return $fn();
        } catch (\Throwable $e) {
            report($e);

            return $default;
        }
    }
}
