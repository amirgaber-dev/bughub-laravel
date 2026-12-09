<?php

namespace AmirGaberDev\BugHub\Console;

use AmirGaberDev\BugHub\Models\RequestLog;
use Illuminate\Console\Command;

class PruneRequestsCommand extends Command
{
    protected $signature = 'bughub:prune-requests';

    protected $description = 'Delete request log rows older than bughub.request_log.days';

    public function handle(): int
    {
        $n = RequestLog::where('created_at', '<', now()->subDays((int) config('bughub.request_log.days', 3)))->delete();
        $this->info("Pruned {$n} request log rows.");

        return self::SUCCESS;
    }
}
