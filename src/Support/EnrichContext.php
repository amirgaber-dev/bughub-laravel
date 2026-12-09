<?php

namespace AmirGaberDev\BugHub\Support;

use Carbon\Carbon;

/** What a provider knows about the report being enriched. */
class EnrichContext
{
    /** @var array<int, array{0: string, 1: int|string}> ids the log reader should also look for */
    private array $logIds = [];

    public function __construct(
        public ?Account $reporter,
        public ?Account $other,
        public ?Carbon $occurredAt,
        public int $happenedAgo = 0,
        public ?string $app = null,
        public ?string $platform = null,
        public array $payload = [],
    ) {
    }

    /** Also search the logs for `<kind>_id: <id>` / `<kind> #<id>` (a trip, an order). */
    public function addLogId(string $kind, int|string $id): void
    {
        $this->logIds[] = [$kind, $id];
    }

    public function logIds(): array
    {
        return $this->logIds;
    }

    /** The project's own values from the app (`setContext`), when the hub forwards them. */
    public function custom(?string $key = null, mixed $default = null): mixed
    {
        $custom = is_array($this->payload['custom'] ?? null) ? $this->payload['custom'] : [];

        return $key === null ? $custom : ($custom[$key] ?? $default);
    }
}
