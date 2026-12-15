<?php

namespace AmirGaberDev\BugHub\Tests\Feature;

use AmirGaberDev\BugHub\Support\AccountsFile;
use AmirGaberDev\BugHub\Support\ConfigFile;
use AmirGaberDev\BugHub\Support\Signature;
use AmirGaberDev\BugHub\Tests\Fakes\FakeResolver;
use AmirGaberDev\BugHub\Tests\Fakes\Models\CompanyUser;
use AmirGaberDev\BugHub\Tests\TestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

/** `bughub:setup` in a project of its own (a temporary base path): what it writes, what it asks, and that it stops there. */
class SetupCommandTest extends TestCase
{
    private const LAYOUT = 'resources/views/admin/layouts/master.blade.php';

    private static int $n = 0;

    private string $base;

    private string $ns;

    private array $setup;

    protected function setUp(): void
    {
        parent::setUp();
        // a namespace of its own each time: PHP keeps a class it has read once
        $this->ns = 'SetupApp' . ++self::$n;
        $this->base = sys_get_temp_dir() . '/bughub-setup-' . uniqid();
        $this->write('composer.json', json_encode(['autoload' => ['psr-4' => [$this->ns . '\\' => 'app/']]]));
        @mkdir("{$this->base}/app", 0775, true);
        $this->write('config/bughub.php', file_get_contents(__DIR__ . '/../../config/bughub.php'));
        $this->write(self::LAYOUT, "<html>\n<body>\n    @yield('content')\n</body>\n</html>\n");
        $this->app->setBasePath($this->base);
        config(['bughub.account_resolver' => null, 'auth.guards.admin' => ['driver' => 'session', 'provider' => 'users']]);
        Schema::create('company_users', function (Blueprint $t) {
            $t->id();
            $t->string('mobile');
            $t->string('name');
        });
        $this->setup = ['project' => 'demo', 'ready' => true, 'types' => [['word' => 'company', 'name' => 'Company', 'model' => CompanyUser::class, 'phone_column' => 'mobile', 'name_column' => 'name']],
            'parts' => ['deploy' => 'server', 'exceptions' => 'server', 'widget' => 'dashboard'], 'guard' => 'admin', 'layout' => self::LAYOUT];
        Http::fake(['hub.test/*' => fn () => Http::response(['data' => $this->setup])]);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->deleteDirectory($this->base);
        parent::tearDown();
    }

    private function write(string $path, string $text): void
    {
        @mkdir(dirname("{$this->base}/$path"), 0775, true);
        file_put_contents("{$this->base}/$path", $text);
    }

    private function text(string $path): string
    {
        return (string) file_get_contents("{$this->base}/$path");
    }

    /** @return array<string, string> every file of the project */
    private function project(): array
    {
        $out = [];
        foreach ((new Filesystem())->allFiles($this->base) as $f) {
            $out[$f->getRelativePathname()] = $f->getContents();
        }

        return $out;
    }

    public function test_it_writes_the_files_the_card_shows_and_a_second_run_changes_nothing(): void
    {
        $this->artisan('bughub:setup')->expectsOutputToContain('company → ' . CompanyUser::class . ': matched (متطابق ✓)')->expectsOutputToContain('6 change(s) written.')->assertExitCode(0);

        $accounts = $this->text('app/BugHub/Accounts.php');
        $this->assertStringContainsString("namespace {$this->ns}\\BugHub;", $accounts);
        $this->assertStringContainsString("'company' => \\" . CompanyUser::class . '::class,', $accounts);
        $this->assertStringContainsString("'company' => ['mobile', 'name'],", $accounts);
        $config = require "{$this->base}/config/bughub.php";
        $this->assertSame(["{$this->ns}\\BugHub\\Accounts", 'server', 'server', 'admin'], [$config['account_resolver'], $config['deploy']['part'], $config['exceptions']['part'], $config['widget']['guard']]);
        $this->assertStringContainsString("<x-bughub::widget floating />\n</body>", $this->text(self::LAYOUT));

        // the file works: the account by its phone, its id and its model
        CompanyUser::create(['mobile' => '0500000001', 'name' => 'Sara']);
        $class = $config['account_resolver'];
        $a = (new $class())->findByPhone('0500000001');
        $this->assertSame(['company', 'Sara', '0500000001'], [$a->type, $a->name, $a->phone]);
        $this->assertSame('Sara', (new $class())->find('company', 1)->name);
        $this->assertNull((new $class())->identify(new \stdClass()));

        $before = $this->project();
        $this->artisan('bughub:setup')->expectsOutputToContain('Nothing to change.')->assertExitCode(0);
        $this->artisan('bughub:setup', ['--force' => true])->expectsOutputToContain('Nothing to change.')->assertExitCode(0);
        $this->assertSame($before, $this->project());
        $this->assertSame(1, substr_count($this->text(self::LAYOUT), '<x-bughub::widget'));
    }

    public function test_the_question_is_signed_and_reads_only(): void
    {
        $this->artisan('bughub:setup')->assertExitCode(0);
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $r) => $r->method() === 'GET' && $r->url() === 'https://hub.test/api/server/v1/setup'
            && $r->header('X-BugHub-Signature')[0] === Signature::forRequest($r->header('X-BugHub-Timestamp')[0], 'GET', '/api/server/v1/setup', '', self::KEY));
    }

    public function test_it_says_which_env_keys_are_missing_and_why_the_hub_refused(): void
    {
        $before = $this->project();
        config(['bughub.project' => '', 'bughub.server_key' => null]);
        $this->artisan('bughub:setup')->expectsOutputToContain('Missing in .env: BUGHUB_PROJECT, BUGHUB_SERVER_KEY')->assertExitCode(1);
        Http::assertNothingSent();
        $this->assertSame($before, $this->project());
    }

    /** @dataProvider refusals */
    #[\PHPUnit\Framework\Attributes\DataProvider('refusals')]
    public function test_a_refusal_writes_nothing(int $status, string $says): void
    {
        $this->app->forgetInstance(\Illuminate\Http\Client\Factory::class);
        Http::clearResolvedInstances();
        Http::fake(['hub.test/*' => Http::response(['message' => 'no backend part'], $status)]);
        $before = $this->project();
        $this->artisan('bughub:setup')->expectsOutputToContain($says)->assertExitCode(1);
        $this->assertSame($before, $this->project());
    }

    public static function refusals(): array
    {
        return [[401, 'check BUGHUB_PROJECT and BUGHUB_SERVER_KEY'], [404, 'does not know bughub:setup yet'], [422, 'no backend part']];
    }

    public function test_an_accounts_file_that_differs_is_shown_and_kept_unless_he_says_so(): void
    {
        $this->artisan('bughub:setup')->assertExitCode(0);
        $mine = str_replace("'company' =>", "'company' => /* mine */", $this->text('app/BugHub/Accounts.php'));
        $this->write('app/BugHub/Accounts.php', $mine);

        $this->artisan('bughub:setup')->expectsOutputToContain('/* mine */')->expectsConfirmation('Replace app/BugHub/Accounts.php?', 'no')->assertExitCode(1);
        $this->assertSame($mine, $this->text('app/BugHub/Accounts.php'));

        $this->artisan('bughub:setup')->expectsConfirmation('Replace app/BugHub/Accounts.php?', 'yes')->assertExitCode(0);
        $this->assertStringNotContainsString('mine', $this->text('app/BugHub/Accounts.php'));

        $this->write('app/BugHub/Accounts.php', $mine);
        $this->artisan('bughub:setup', ['--force' => true])->assertExitCode(0);
        $this->assertStringNotContainsString('mine', $this->text('app/BugHub/Accounts.php'));

        // copied from the card: no empty line at its end, Windows line ends
        $copied = str_replace("\n", "\r\n", rtrim($this->text('app/BugHub/Accounts.php')));
        $this->write('app/BugHub/Accounts.php', $copied);
        $this->artisan('bughub:setup')->expectsOutputToContain('Nothing to change.')->assertExitCode(0);
        $this->assertSame($copied, $this->text('app/BugHub/Accounts.php'));
    }

    public function test_a_resolver_and_values_of_his_own_are_his_to_replace(): void
    {
        $this->write('config/bughub.php', ConfigFile::set($this->text('config/bughub.php'), ['account_resolver' => '\\' . FakeResolver::class . '::class', 'widget.guard' => "'staff'"]));
        $before = $this->project();
        $q = "config/bughub.php has widget.guard = \"staff\", the hub says \"admin\". Use the hub's?";
        $this->artisan('bughub:setup')->expectsConfirmation("Write {$this->ns}\\BugHub\\Accounts and use it instead?", 'no')->expectsConfirmation($q, 'no')->assertExitCode(1);
        $config = require "{$this->base}/config/bughub.php";
        $this->assertSame([FakeResolver::class, 'staff', 'server'], [$config['account_resolver'], $config['widget']['guard'], $config['deploy']['part']]);
        $this->assertFileDoesNotExist("{$this->base}/app/BugHub/Accounts.php");
        $this->assertNotSame($before, $this->project());

        $this->artisan('bughub:setup', ['--force' => true])->assertExitCode(0);
        $config = require "{$this->base}/config/bughub.php";
        $this->assertSame(["{$this->ns}\\BugHub\\Accounts", 'admin'], [$config['account_resolver'], $config['widget']['guard']]);
    }

    public function test_the_widget_goes_in_once_and_only_with_a_dashboard(): void
    {
        // in a partial the layout includes: no second button
        $this->write('resources/views/admin/footer.blade.php', '<x-bughub::widget />');
        $this->artisan('bughub:setup')->expectsOutputToContain('resources/views/admin/footer.blade.php already')->assertExitCode(0);
        $this->assertStringNotContainsString('x-bughub', $this->text(self::LAYOUT));

        // the hub's own line in a Blade comment is not one
        $this->write('resources/views/admin/footer.blade.php', '{{-- <x-bughub::widget /> --}}');
        $this->setup['parts']['widget'] = null;
        $this->artisan('bughub:setup')->expectsOutputToContain('no dashboard part')->assertExitCode(0);
        $this->assertStringNotContainsString('x-bughub', $this->text(self::LAYOUT));

        // one line, Windows line ends
        $this->setup['parts']['widget'] = 'dashboard';
        $this->write(self::LAYOUT, "<body>\r\n  <main></main></body>\r\n</html>");
        $this->artisan('bughub:setup')->assertExitCode(0);
        $this->assertSame("<body>\r\n  <main></main><x-bughub::widget floating />\r\n</body>\r\n</html>", $this->text(self::LAYOUT));
    }

    public function test_the_plain_tag_an_older_setup_left_before_the_end_floats_and_one_in_a_header_stays(): void
    {
        $this->write(self::LAYOUT, "<body>\n    @yield('content')\n<x-bughub::widget />\n</body>\n");
        $this->artisan('bughub:setup')->expectsOutputToContain('the button floats')->assertExitCode(0);
        $this->assertSame($new = "<body>\n    @yield('content')\n<x-bughub::widget floating />\n</body>\n", $this->text(self::LAYOUT));
        $this->artisan('bughub:setup')->expectsOutputToContain('Nothing to change.')->assertExitCode(0);
        $this->assertSame($new, $this->text(self::LAYOUT));

        // in a header it is the button: his, as it is
        $this->write(self::LAYOUT, $header = "<body>\n<header><x-bughub::widget /></header>\n@yield('content')\n</body>\n");
        $this->artisan('bughub:setup')->expectsOutputToContain('Nothing to change.')->assertExitCode(0);
        $this->assertSame($header, $this->text(self::LAYOUT));

        // a layout whose own button opens it needs no floating one
        config(['bughub.widget.button' => false]);
        $this->write(self::LAYOUT, "<body>\n</body>\n");
        $this->artisan('bughub:setup')->assertExitCode(0);
        $this->assertSame("<body>\n<x-bughub::widget />\n</body>\n", $this->text(self::LAYOUT));
    }

    public function test_a_config_published_before_takes_the_buttons_settings_from_env(): void
    {
        $old = fn (array $v) => preg_replace_callback("/('(floating|button|label|primary)'\s*=> )env\([^)]*\)/", fn ($m) => $m[1] . $v[$m[2]], file_get_contents(__DIR__ . '/../../config/bughub.php'));
        $this->write('config/bughub.php', $old(['floating' => 'false', 'button' => 'true', 'label' => "'It\\'s a bug'", 'primary' => 'null']));
        $this->artisan('bughub:setup')->expectsOutputToContain("widget.floating = env('BUGHUB_WIDGET_FLOATING')")->assertExitCode(0);
        $code = $this->text('config/bughub.php');
        $this->assertSame(["env('BUGHUB_WIDGET_FLOATING')", "env('BUGHUB_WIDGET_BUTTON', true)", "env('BUGHUB_WIDGET_LABEL', 'It\\'s a bug')", "env('BUGHUB_WIDGET_PRIMARY')"],
            array_map(fn ($k) => ConfigFile::source($code, "widget.$k"), ['floating', 'button', 'label', 'primary']));
        $this->assertSame("It's a bug", (require "{$this->base}/config/bughub.php")['widget']['label']);
        $this->artisan('bughub:setup')->expectsOutputToContain('Nothing to change.')->assertExitCode(0);
        $this->assertSame($code, $this->text('config/bughub.php'));

        // the default written by hand is the same default; a «true» stays one; an expression of his own is his
        foreach (["env('BUGHUB_WIDGET_FLOATING', false)" => "env('BUGHUB_WIDGET_FLOATING')", 'true' => "env('BUGHUB_WIDGET_FLOATING', true)", "env('MY_FLOAT', true)" => "env('MY_FLOAT', true)"] as $was => $is) {
            $this->write('config/bughub.php', $old(['floating' => $was, 'button' => "env('BUGHUB_WIDGET_BUTTON', true)", 'label' => 'null', 'primary' => 'null']));
            $this->artisan('bughub:setup')->assertExitCode(0);
            $this->assertSame($is, ConfigFile::source($this->text('config/bughub.php'), 'widget.floating'));
        }
    }

    public function test_what_env_says_about_the_button_leaves_the_tag_alone(): void
    {
        $plain = "<body>\n<x-bughub::widget />\n</body>\n";
        foreach ([true, false] as $env) {
            config(['bughub.widget.floating' => $env]);
            $this->write(self::LAYOUT, $plain);
            $this->artisan('bughub:setup')->assertExitCode(0);
            $this->assertSame($plain, $this->text(self::LAYOUT));
        }
    }

    public function test_a_layout_outside_the_project_is_never_touched(): void
    {
        $out = sys_get_temp_dir() . '/bughub-outside.blade.php';
        file_put_contents($out, '<body></body>');
        foreach (['../bughub-outside.blade.php', 'resources/views/none.blade.php', 'composer.json'] as $path) {
            $this->setup['layout'] = $path;
            $this->artisan('bughub:setup')->expectsOutputToContain('not found in this project')->assertExitCode(1);
        }
        $this->assertSame('<body></body>', file_get_contents($out));
        unlink($out);
    }

    public function test_what_does_not_match_is_said_for_each_type(): void
    {
        $this->setup['types'][] = ['word' => 'driver', 'name' => 'Driver', 'model' => 'App\\Models\\Nowhere', 'phone_column' => null, 'name_column' => null];
        $this->setup['types'][] = ['word' => 'parent', 'name' => "Parent\n*/", 'model' => null];
        $this->setup['types'][0]['phone_column'] = 'phone';
        $this->setup['guard'] = 'nobody';
        $this->artisan('bughub:setup')
            ->expectsOutputToContain('has no column phone')
            ->expectsOutputToContain('the class App\\Models\\Nowhere does not exist here')
            ->expectsOutputToContain("parent: no model in the hub's card")
            ->expectsOutputToContain('the guard «nobody» is not in config/auth.php')
            ->assertExitCode(1);
        $this->assertStringContainsString("// 'parent' => your model for «Parent", $this->text('app/BugHub/Accounts.php'));
    }

    public function test_with_no_model_saved_yet_it_writes_nothing(): void
    {
        $this->setup['types'][0]['model'] = null;
        $before = $this->project();
        $this->artisan('bughub:setup')->expectsOutputToContain('No account type has a model in the hub yet')->assertExitCode(1);
        $this->assertSame($before, $this->project());
    }

    public function test_nothing_from_the_hub_becomes_code(): void
    {
        $bad = AccountsFile::types([
            ['word' => "a' => system('x'), 'b", 'name' => "N\n} evil(); /*", 'model' => 'App\\X::class]; evil(); //', 'phone_column' => "p'; evil()", 'name_column' => 'ok'],
            ['word' => "w'", 'name' => '?> <?php evil();', 'model' => 'App\\User', 'phone_column' => null, 'name_column' => null], 'junk', ['word' => ['x']],
        ]);
        $this->assertSame([null, 'App\\User'], array_column($bad, 'model'));
        $code = AccountsFile::code($bad);
        $evil = array_filter(token_get_all($code, TOKEN_PARSE), fn ($t) => is_array($t) && $t[0] === T_STRING && in_array($t[1], ['evil', 'system'], true));
        $this->assertSame([], $evil);
    }

    public function test_the_config_file_keeps_everything_else(): void
    {
        $code = "<?php\n\n// top\nreturn array(\n    'a' => env('A', ['x' => 1]), // why\n    'deploy' => [\n        'part' => env('PART', 'x'),   // the part\n        'list' => ['part' => 'no'],\n    ],\n    'n' => fn () => ['part' => 2],\n);\n";
        $new = ConfigFile::set($code, ['deploy.part' => "'y'", 'deploy.more' => '1', 'widget.guard' => "'admin'"]);
        $this->assertSame("<?php\n\n// top\nreturn array(\n    'widget' => ['guard' => 'admin'],\n    'a' => env('A', ['x' => 1]), // why\n    'deploy' => [\n        'more' => 1,\n        'part' => 'y',   // the part\n        'list' => ['part' => 'no'],\n    ],\n    'n' => fn () => ['part' => 2],\n);\n", $new);
        $this->expectException(\RuntimeException::class);
        ConfigFile::set("<?php\nreturn array_merge([], ['deploy' => []]);", ['deploy.part' => "'y'"]);
    }
}
