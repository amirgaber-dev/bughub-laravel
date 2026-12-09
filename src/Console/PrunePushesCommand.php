<?php

namespace AmirGaberDev\BugHub\Console;

use AmirGaberDev\BugHub\Models\PushLog;
use Illuminate\Console\Command;

class PrunePushesCommand extends Command
{
    protected $signature = 'bughub:prune-pushes';

    protected $description = 'Delete push log rows older than bughub.push_log.keep_days';

    public function handle(): int
    {
        $n = PushLog::where('created_at', '<', now()->subDays((int) config('bughub.push_log.keep_days', 3)))->delete();
        $this->info("Pruned {$n} push log rows.");

        return self::SUCCESS;
    }
}
