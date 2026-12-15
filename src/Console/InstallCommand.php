<?php

namespace AmirGaberDev\BugHub\Console;

use Illuminate\Console\Command;

/** One-off setup helper: publishes the config, checks the env keys and prints what to add to the project. */
class InstallCommand extends Command
{
    protected $signature = 'bughub:install {--force : overwrite an already published config} {--skip-publish : do not publish the config}';

    protected $description = 'Publish the BugHub config, check the env keys and print the lines to add to the project';

    public function handle(): int
    {
        if (! $this->option('skip-publish')) {
            $this->call('vendor:publish', ['--tag' => 'bughub-config', '--force' => (bool) $this->option('force')]);
        }

        $this->newLine();
        $this->info('1. Environment (.env)');
        $missing = 0;
        foreach (['hub_url' => 'BUGHUB_URL', 'project' => 'BUGHUB_PROJECT', 'server_key' => 'BUGHUB_SERVER_KEY'] as $key => $env) {
            if (config("bughub.$key")) {
                $this->line("   <fg=green>✓</> $env is set");
            } else {
                $this->line("   <fg=red>✗</> $env is missing");
                $missing++;
            }
        }
        if ($missing) {
            $this->warn('   Set the missing keys (the hub shows them under the project), then run `php artisan config:clear`.');
        }

        $this->newLine();
        $this->info('2. Next');
        $this->line('   php artisan migrate                # the push log and the request log');
        $this->line('   php artisan bughub:setup           # writes the rest from the hub: your accounts, the config, the widget');
        $this->line('   php artisan bughub:deployed        # add to the end of your deploy script');

        $prefix = trim((string) config('bughub.route_prefix', 'bughub'), '/');
        $this->newLine();
        $this->info('3. Routes');
        $this->line("   Registered by the package: POST /{$prefix}/enrich and POST /{$prefix}/notify (signed by the hub).");
        if (config('bughub.page.auto_register')) {
            $this->line('   The reports page is registered at /' . trim((string) config('bughub.page.prefix'), '/') . ' (off until BUGHUB_PAGE=true).');
        } else {
            $this->line('   Add the reports page inside your own admin route group:');
            $this->line("       \\AmirGaberDev\\BugHub\\BugHub::pageRoutes(['prefix' => 'bughub-reports']);");
        }

        $this->newLine();
        $this->info('4. Sidebar link (Blade), for the reports page');
        $this->line("   <a href=\"{{ route('bughub.index') }}\">Test reports</a>");

        $this->newLine();
        $this->info('5. By hand instead of bughub:setup');
        $this->line('   <x-bughub::widget floating /> before </body> in your admin layout (or <x-bughub::widget /> inside its header), and in config/bughub.php:');
        $this->line('   account_resolver, the parts and widget.guard (context_providers and push_sender are optional): see the README.');

        return self::SUCCESS;
    }
}
