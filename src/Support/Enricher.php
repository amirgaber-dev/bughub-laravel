<?php

namespace AmirGaberDev\BugHub\Support;

use AmirGaberDev\BugHub\BugHub;
use AmirGaberDev\BugHub\Contracts\ContextProvider;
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

        $logs = $this->safely(fn () => $this->logs->read(array_filter([$reporter, $other]), [$phone, $otherPhone], $ctx->logIds(), $ago));

        $data = [
            'server_logs'    => $logs,
            'happened_ago'   => $ago,
            'account_found'  => (bool) $reporter,
            'reporter_state' => $reporter?->toArray(),
            'pushes'         => $reporter ? $this->safely(fn () => BugHub::recentPushes($reporter), []) : [],
            'other_party'    => $otherPhone ? [
                'phone'   => Phone::mask($otherPhone),
                'found'   => (bool) $other,
                'account' => $other?->toArray(),
                'pushes'  => $other ? $this->safely(fn () => BugHub::recentPushes($other), []) : [],
            ] : null,
            'snapshots'      => $snapshots,
            'provider_errors' => $errors ?: null,
            'agent'          => ['name' => 'amirgaber-dev/bughub-laravel', 'at' => now()->toIso8601String()],
        ];

        return Sanitizer::clean(array_filter($data, fn ($v) => $v !== null && $v !== []));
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
