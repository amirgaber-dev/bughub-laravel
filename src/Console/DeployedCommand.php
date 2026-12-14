<?php

namespace AmirGaberDev\BugHub\Console;

use AmirGaberDev\BugHub\Support\HubClient;
use Illuminate\Console\Command;
use Symfony\Component\Process\Process;

/** For the end of deploy.sh: reports the commits since the last deployed sha, so the hub releases the reports they fix. */
class DeployedCommand extends Command
{
    protected $signature = 'bughub:deployed {--part= : the hub part (default bughub.deploy.part)} {--note= : free note} {--head= : the deployed sha (default git HEAD)} {--dry-run}';

    protected $description = 'Report the commits deployed since the last run to the BugHub';

    public function handle(HubClient $hub): int
    {
        if (! config('bughub.enabled') || ! $hub->configured()) {
            $this->line('BugHub is off or not configured: nothing sent.');

            return self::SUCCESS;     // never break a deploy
        }
        $head = $this->option('head') ?: $this->git(['rev-parse', 'HEAD']);
        if (! $head) {
            $this->warn('Not a git checkout: nothing sent.');

            return self::SUCCESS;
        }
        $file = (string) config('bughub.deploy.state_file');
        $last = is_file($file) ? trim((string) file_get_contents($file)) : '';
        $max = (int) config('bughub.deploy.max_commits', 500);
        $range = $last && $this->git(['cat-file', '-t', $last]) === 'commit' ? "{$last}..{$head}" : null;
        $out = $range ? $this->git(['rev-list', '--max-count=' . $max, $range]) : $this->git(['rev-list', '--max-count=50', $head]);
        $commits = array_values(array_filter(preg_split('/\s+/', (string) $out)));
        if ($head === $last) {
            $commits = [];
        }
        $part = $this->option('part') ?: config('bughub.deploy.part');
        if ($this->option('dry-run')) {
            $this->line(json_encode(['part' => $part, 'commits' => $commits] + (($map = self::resolverMap()) !== null ? ['resolver' => $map] : []), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }
        try {
            $res = $hub->post('deployments', ['part' => $part, 'commits' => $commits, 'note' => $this->option('note') ?: 'deploy ' . substr($head, 0, 7)]
                + (($map = self::resolverMap()) !== null ? ['resolver' => $map] : []));
        } catch (\Throwable $e) {
            $this->warn('BugHub: ' . $e->getMessage());   // a failed report must not fail the deploy; the next run resends the range

            return self::SUCCESS;
        }
        @mkdir(dirname($file), 0775, true);
        file_put_contents($file, $head);
        $released = $res['data']['released'] ?? [];
        $this->info(count($commits) . ' commits sent; released reports: ' . ($released ? implode(',', $released) : 'none'));

        return self::SUCCESS;
    }

    /**
     * The account map of the app's resolver, for the hub's «ربط الحسابات: متطابق / ناقص»: each word the apps send, its
     * model, and whether that class is there. Only a resolver that tells it (a public `map()`, as the hub's setup card
     * writes Accounts.php); none, or one that fails: null, and nothing is sent. Never a row of data, only class names.
     *
     * @return ?array<int, array{word: string, model: ?string, exists: bool}>
     */
    public static function resolverMap(): ?array
    {
        try {
            $resolver = \AmirGaberDev\BugHub\BugHub::resolver();
            if (! $resolver || ! method_exists($resolver, 'map')) {
                return null;
            }
            $out = [];
            foreach ((array) $resolver->map() as $word => $model) {
                $model = is_string($model) ? ltrim($model, '\\') : null;
                $out[] = ['word' => (string) $word, 'model' => $model, 'exists' => $model !== null && class_exists($model)];
            }

            return array_slice($out, 0, 50);
        } catch (\Throwable) {
            return null;   // never break a deploy
        }
    }

    private function git(array $args): ?string
    {
        $p = new Process(array_merge(['git'], $args), config('bughub.deploy.git_path') ?: base_path());
        $p->run();

        return $p->isSuccessful() ? trim($p->getOutput()) : null;
    }
}
