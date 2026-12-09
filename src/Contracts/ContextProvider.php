<?php

namespace AmirGaberDev\BugHub\Contracts;

use AmirGaberDev\BugHub\Support\EnrichContext;

/** A named snapshot of what the project knows at the moment of a report (a trip, an order…). */
interface ContextProvider
{
    /** The key of the snapshot in the answer: `snapshots.<name>`. */
    public function name(): string;

    /**
     * The snapshot, or null when there is nothing to show. May call `$context->addLogId('trip', 12)` so the log
     * reader also looks for that id. A provider that throws is skipped, never failing the enrichment.
     */
    public function provide(EnrichContext $context): ?array;
}
