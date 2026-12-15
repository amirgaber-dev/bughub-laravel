<?php

namespace AmirGaberDev\BugHub\Console;

use AmirGaberDev\BugHub\Support\AccountsFile;
use AmirGaberDev\BugHub\Support\ConfigFile;
use AmirGaberDev\BugHub\Support\HubClient;
use AmirGaberDev\BugHub\Support\TextDiff;
use AmirGaberDev\BugHub\View\Components\Widget;
use Illuminate\Console\Command;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Console\Formatter\OutputFormatter;

/**
 * Writes what the hub's server card says («ابدأ هنا»), from its saved settings: `app/BugHub/Accounts.php`, the values in
 * `config/bughub.php` and the widget's line in the dashboard's layout; then compares the account map with the project's
 * types, as the hub does with what `bughub:deployed` sends. A second run changes nothing.
 */
class SetupCommand extends Command
{
    protected $signature = 'bughub:setup {--force : replace what differs without asking}';

    protected $description = 'Write the BugHub files of this project (accounts, config, widget) from its settings in the hub';

    /** The button's settings a .env may say: a published config that has them as plain values gets the env() form. */
    private const ENV = ['floating' => 'BUGHUB_WIDGET_FLOATING', 'button' => 'BUGHUB_WIDGET_BUTTON', 'label' => 'BUGHUB_WIDGET_LABEL', 'primary' => 'BUGHUB_WIDGET_PRIMARY'];

    private int $changed = 0;

    private int $left = 0;

    public function handle(HubClient $hub): int
    {
        $this->changed = $this->left = 0;
        $missing = array_keys(array_filter(['BUGHUB_URL' => ! config('bughub.hub_url'), 'BUGHUB_PROJECT' => ! config('bughub.project'), 'BUGHUB_SERVER_KEY' => ! config('bughub.server_key')]));
        if ($missing) {
            $this->error('Missing in .env: ' . implode(', ', $missing));
            $this->line('The hub\'s «ابدأ هنا» (Start here) page has the lines; the server key comes from the project\'s admin.' . ($this->laravel->configurationIsCached() ? ' Then run `php artisan config:clear`.' : ''));

            return self::FAILURE;
        }
        try {
            $data = $hub->get('setup')['data'] ?? null;
        } catch (\Throwable $e) {
            $this->error(match ($e->getCode()) {
                401 => 'The hub refused the signature: check BUGHUB_PROJECT and BUGHUB_SERVER_KEY in .env, and this machine\'s clock.',
                404 => 'This hub does not know bughub:setup yet: update it, or use the manual steps in the card.',
                default => 'BugHub: ' . $e->getMessage(),
            });

            return self::FAILURE;
        }
        if (! is_array($data) || ! is_array($data['parts'] ?? null)) {
            $this->error('The hub\'s answer is not the project\'s setup: nothing written.');

            return self::FAILURE;
        }
        $types = AccountsFile::types($data['types'] ?? []);
        if (! array_filter(array_column($types, 'model'))) {
            $this->error('No account type has a model in the hub yet: nothing written.');
            $this->line('Open the server\'s card on the hub\'s «ابدأ هنا» (Start here) page, press «تعديل الإعداد» (Edit the setup), save the model of each type, then run this again.');

            return self::FAILURE;
        }
        $this->line('Settings of <info>' . OutputFormatter::escape((string) config('bughub.project')) . '</info> read from the hub.');

        $config = config_path('bughub.php');
        if (! is_file($config)) {
            $this->callSilent('vendor:publish', ['--tag' => 'bughub-config']);
            is_file($config) ? $this->done('config/bughub.php', 'published') : $this->todo('config/bughub.php', 'could not be published: run `php artisan bughub:install`');
        }
        $resolver = trim($this->laravel->getNamespace(), '\\') . '\\BugHub\\Accounts';
        if ($this->mayUse($config, $resolver)) {
            $this->accounts($types);
            $this->config($config, $data, $resolver);
        } else {
            $this->config($config, $data, null);
        }
        $this->layout($data);
        $ok = $this->check($types, $data);

        $this->newLine();
        $this->line($this->changed ? "{$this->changed} change(s) written." : 'Nothing to change.');
        if ($this->changed && $this->laravel->configurationIsCached()) {
            $this->callSilent('config:clear');
            $this->line('The cached config was cleared: run `php artisan config:cache` again if this server caches it.');
        }
        $this->line('Next: add `php artisan bughub:deployed` to the end of your deploy script.');

        return $ok && ! $this->left ? self::SUCCESS : self::FAILURE;
    }

    /** The project may have a resolver of its own: it is replaced only if the developer says so. */
    private function mayUse(string $config, string $resolver): bool
    {
        $now = is_file($config) ? (self::read($config)['account_resolver'] ?? null) : null;
        if (! is_string($now) || $now === '' || ltrim($now, '\\') === $resolver || $this->option('force')) {
            return true;
        }
        $this->warn("config/bughub.php already uses {$now} as the account resolver.");
        if ($this->confirm("Write {$resolver} and use it instead?", false)) {
            return true;
        }
        $this->same('app/BugHub/Accounts.php', 'not written: your own resolver stays');

        return false;
    }

    private function accounts(array $types): void
    {
        $file = app_path('BugHub/Accounts.php');
        $name = 'app/BugHub/Accounts.php';
        $new = AccountsFile::code($types, trim($this->laravel->getNamespace(), '\\') . '\\BugHub');
        $old = is_file($file) ? (string) file_get_contents($file) : null;
        // copied from the card by hand: the same file, whatever its line ends and its last empty line
        if ($old !== null && self::plain($old) === self::plain($new)) {
            $this->same($name);

            return;
        }
        if ($old !== null) {
            $this->warn("{$name} is there and differs (- yours, + the hub's):");
            foreach (TextDiff::lines(rtrim($old), rtrim($new)) as $line) {
                $this->line('  <fg=' . ($line[0] === '+' ? 'green' : 'red') . '>' . OutputFormatter::escape($line) . '</>');
            }
            if (! $this->option('force') && ! $this->confirm("Replace {$name}?", false)) {
                $this->todo($name, 'yours stays (--force replaces it)');

                return;
            }
        }
        $this->write($file, $new) ? $this->done($name, $old === null ? 'written' : 'replaced') : $this->todo($name, 'could not be written');
    }

    private function config(string $file, array $data, ?string $resolver): void
    {
        if (! is_file($file)) {
            return;
        }
        $part = fn (string $key) => is_string($data['parts'][$key] ?? null) && $data['parts'][$key] !== '' ? $data['parts'][$key] : null;
        $want = array_filter([
            'account_resolver' => $resolver,
            'deploy.part' => $part('deploy'),
            'exceptions.part' => $part('exceptions'),
            'widget.part' => $part('widget'),
            'widget.guard' => $part('widget') !== null && is_string($data['guard'] ?? null) && $data['guard'] !== '' ? $data['guard'] : null,
        ], fn ($v) => $v !== null);
        $now = self::read($file);
        $shipped = require __DIR__ . '/../../config/bughub.php';
        $set = [];
        $left = $this->left;
        foreach ($want as $key => $value) {
            $has = Arr::get($now, $key);
            if ($has === $value || ($key === 'account_resolver' && is_string($has) && ltrim($has, '\\') === $value)) {
                continue;
            }
            // a value the developer wrote himself, neither empty nor the package's own
            $own = $key !== 'account_resolver' && $has !== null && $has !== '' && $has !== Arr::get($shipped, $key);
            if ($own && ! $this->option('force') && ! $this->confirm("config/bughub.php has {$key} = " . json_encode($has) . ", the hub says " . json_encode($value) . '. Use the hub\'s?', false)) {
                $this->todo('config/bughub.php', "{$key} stays " . json_encode($has));
                continue;
            }
            $set[$key] = $value;
        }
        $code = (string) file_get_contents($file);
        $env = $part('widget') !== null ? self::env($code) : [];
        if ($set || $env) {
            try {
                $new = ConfigFile::set($code, array_map(fn ($v) => $v === $resolver ? "{$v}::class" : var_export($v, true), $set) + $env);
                $read = self::evaluate($new);
                $expected = $now;
                foreach ($set as $key => $value) {
                    Arr::set($expected, $key, $value);
                }
                foreach (array_keys($env) as $key) {
                    Arr::set($expected, $key, Arr::get($read, $key));
                }
                // written only when the new file says exactly the old one with these values
                if ($read != $expected) {
                    throw new \RuntimeException('the file is not in the shape the package publishes');
                }
                if (! $this->write($file, $new)) {
                    throw new \RuntimeException('it could not be written');
                }
                foreach ($set as $key => $value) {
                    $this->done('config/bughub.php', "{$key} = {$value}");
                }
                foreach ($env as $key => $value) {
                    $this->done('config/bughub.php', "{$key} = {$value}");
                }
            } catch (\Throwable $e) {
                $this->todo('config/bughub.php', 'left as it was (' . $e->getMessage() . '). Set it by hand:');
                foreach ($set as $key => $value) {
                    $this->line("       {$key} => " . ($value === $resolver ? "{$value}::class" : var_export($value, true)));
                }
                foreach ($env as $key => $value) {
                    $this->line("       {$key} => {$value}");
                }
            }
        } elseif ($left === $this->left) {
            $this->same('config/bughub.php');
        }
        // what the file says now, for the check below, even when the config was cached
        $now = self::read($file);
        foreach (array_merge(array_keys($want), array_keys($env)) as $key) {
            config(["bughub.{$key}" => Arr::get($now, $key)]);
        }
    }

    /** @return array<string, string> the widget's keys that are plain values => their env() form, with the same value for who sets nothing */
    private static function env(string $code): array
    {
        $out = [];
        foreach (self::ENV as $key => $name) {
            try {
                $now = ConfigFile::source($code, "widget.{$key}");
            } catch (\Throwable) {
                return [];
            }
            if ($key === 'floating') {
                // «false» was only the default, and would say more than the tag: unset, the tag decides
                if ($now === null || preg_match('/^(null|false|env\(\s*([\'"])BUGHUB_WIDGET_FLOATING\2\s*,\s*(false|null)\s*,?\s*\))$/i', $now)) {
                    $out["widget.{$key}"] = "env('{$name}')";
                } elseif (strtolower($now) === 'true') {
                    $out["widget.{$key}"] = "env('{$name}', true)";
                }
            } elseif ($now !== null && preg_match('/^(true|false|null|\'(?:[^\'\\\\]|\\\\.)*\'|"[^"$\\\\]*")$/i', $now)) {
                $out["widget.{$key}"] = strtolower($now) === 'null' ? "env('{$name}')" : "env('{$name}', {$now})";
            }
        }

        return $out;
    }

    private function layout(array $data): void
    {
        if (empty($data['parts']['widget'])) {
            $this->same('widget', 'no dashboard part: no report button');

            return;
        }
        $path = is_string($data['layout'] ?? null) ? ltrim($data['layout'], '/') : '';
        if ($path === '') {
            $this->todo('widget', 'the card has no layout file: put <x-bughub::widget floating /> before </body> in your dashboard\'s layout');

            return;
        }
        $file = base_path($path);
        $real = realpath($file);
        if (! str_ends_with($path, '.blade.php') || ! $real || ! str_starts_with($real, realpath(base_path()) . DIRECTORY_SEPARATOR)) {
            $this->todo($path, 'not found in this project: check «ملف تخطيط اللوحة» (the dashboard\'s layout file) in the card');

            return;
        }
        $code = (string) file_get_contents($real);
        // a layout with a button of its own ([data-bughub-open]) needs no other; else, at the end of the page, a floating one
        $tag = (Widget::flag('button') ?? true) ? '<x-bughub::widget floating />' : '<x-bughub::widget />';
        if (self::hasWidget($code)) {
            // the plain tag right before </body> (setup's own, before 0.3.1): its button was under the page
            // what .env says about it is the developer's word, and the tag's none
            $new = Widget::flag('floating') !== null ? $code : (string) preg_replace('#<x-bughub::widget\s*/>(?=\s*</body>)#i', $tag, $code, 1);
            if ($new === $code) {
                $this->same($path);
            } else {
                $this->write($real, $new) ? $this->done($path, "{$tag}: the button floats, it was under the page") : $this->todo($path, 'could not be written');
            }

            return;
        }
        // a project may keep it in a partial its layout includes: a second one would show two buttons
        if ($other = $this->widgetElsewhere()) {
            $this->same($path, "the widget is in {$other} already");

            return;
        }
        $at = strripos($code, '</body>');
        if ($at === false) {
            $this->todo($path, 'has no </body>: put <x-bughub::widget floating /> at the end of the page yourself');

            return;
        }
        $line = strrpos(substr($code, 0, $at), "\n");
        $start = $line === false ? 0 : $line + 1;
        $indent = substr($code, $start, $at - $start);
        $eol = str_contains($code, "\r\n") ? "\r\n" : "\n";
        $new = trim($indent) === ''
            ? substr($code, 0, $start) . $indent . $tag . $eol . substr($code, $start)
            : substr($code, 0, $at) . $tag . $eol . substr($code, $at);
        $this->write($real, $new) ? $this->done($path, "{$tag} before </body>") : $this->todo($path, 'could not be written');
    }

    private static function hasWidget(string $blade): bool
    {
        return str_contains((string) preg_replace('/\{\{--.*?--\}\}/s', '', $blade), '<x-bughub::widget');
    }

    private function widgetElsewhere(): ?string
    {
        $views = resource_path('views');
        if (! is_dir($views)) {
            return null;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($views, \FilesystemIterator::SKIP_DOTS)) as $f) {
            if ($f->isFile() && str_ends_with($f->getFilename(), '.blade.php') && self::hasWidget((string) file_get_contents($f->getPathname()))) {
                return ltrim(substr($f->getPathname(), strlen(base_path())), DIRECTORY_SEPARATOR);
            }
        }

        return null;
    }

    /** What `bughub:deployed` will send, against the project's types, as the hub compares them: one line a type. */
    private function check(array $types, array $data): bool
    {
        $this->newLine();
        $this->info('Accounts (ربط الحسابات)');
        $class = config('bughub.account_resolver');
        // a new file an authoritative class map does not know yet
        $file = app_path('BugHub/Accounts.php');
        if (is_string($class) && ! class_exists($class) && is_file($file) && str_ends_with($class, '\\BugHub\\Accounts')) {
            require_once $file;
            $this->warn('   Composer does not find ' . $class . ' by itself: run `composer dump-autoload`.');
        }
        $sent = DeployedCommand::resolverMap();
        if ($sent === null) {
            $this->line('   <fg=yellow>!</> Your account resolver has no public map(), so it cannot be compared: add one that returns word => model.');

            return true;
        }
        $map = array_column($sent, null, 'word');
        $ok = true;
        $say = function (bool $good, string $text) use (&$ok) {
            $this->line('   ' . ($good ? '<fg=green>✓</> ' : '<fg=red>✗</> ') . OutputFormatter::escape($text));
            $ok = $ok && $good;
        };
        foreach ($types as $t) {
            $m = $map[$t['word']] ?? null;
            $wrong = match (true) {
                $t['model'] === null => 'no model in the hub\'s card: save it there, then run this again',
                ! $m => 'not in your resolver\'s map()',
                ! $m['exists'] => "the class {$m['model']} does not exist here",
                $m['model'] !== $t['model'] => "your resolver says {$m['model']}, the hub {$t['model']}",
                default => self::columns($t),
            };
            $say($wrong === null, $t['word'] . ($t['model'] ? " → {$t['model']}" : '') . ': ' . ($wrong ?? 'matched (متطابق ✓)'));
        }
        foreach (array_diff(array_map('strval', array_keys($map)), array_column($types, 'word')) as $word) {
            $say(false, "{$word}: not one of the project's types in the hub");
        }
        $guard = config('bughub.widget.guard');
        if (! empty($data['parts']['widget']) && $guard && ! config("auth.guards.{$guard}")) {
            $say(false, "the guard «{$guard}» is not in config/auth.php");
        }

        return $ok;
    }

    /** The phone and name columns are in the model's table; null when they are, or when the database cannot say. */
    private static function columns(array $type): ?string
    {
        try {
            $model = new $type['model']();
            $schema = Schema::connection($model->getConnectionName());
            $has = array_map('strtolower', $schema->getColumnListing($model->getTable()));
        } catch (\Throwable) {
            return null;
        }
        $gone = $has ? array_diff([$type['phone'] ?? 'phone', $type['label'] ?? 'name'], $has) : [];

        return $gone ? 'the table ' . $model->getTable() . ' has no column ' . implode(', ', $gone) : null;
    }

    /* ---------------------------------------------------------------------------------------------------- files */

    private static function plain(string $text): string
    {
        return rtrim(str_replace("\r\n", "\n", $text));
    }

    private static function read(string $file): array
    {
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($file, true);
        }

        return (array) (static fn () => require $file)();
    }

    private static function evaluate(string $code): array
    {
        $file = tempnam(sys_get_temp_dir(), 'bughub');
        file_put_contents($file, $code);
        try {
            return self::read($file);
        } finally {
            @unlink($file);
        }
    }

    private function write(string $file, string $text): bool
    {
        if (! is_dir(dirname($file)) && ! @mkdir(dirname($file), 0755, true) && ! is_dir(dirname($file))) {
            return false;
        }

        return @file_put_contents($file, $text) !== false;
    }

    private function done(string $what, string $how): void
    {
        $this->changed++;
        $this->line('   <fg=green>✓</> ' . OutputFormatter::escape("{$what}: {$how}"));
    }

    private function same(string $what, string $why = 'already right'): void
    {
        $this->line('   · ' . OutputFormatter::escape("{$what}: {$why}"));
    }

    private function todo(string $what, string $why): void
    {
        $this->left++;
        $this->line('   <fg=yellow>!</> ' . OutputFormatter::escape("{$what}: {$why}"));
    }
}
