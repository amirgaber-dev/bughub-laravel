<?php

namespace AmirGaberDev\BugHub\Tests\Feature;

use AmirGaberDev\BugHub\BugHub;
use AmirGaberDev\BugHub\Support\Signature;
use AmirGaberDev\BugHub\Tests\TestCase;
use Illuminate\Support\Facades\Blade;

class WidgetTest extends TestCase
{
    public function test_hidden_without_identity(): void
    {
        $this->assertSame('', trim(Blade::render('<x-bughub::widget />')));
    }

    public function test_renders_signed_identity_and_hub_script(): void
    {
        BugHub::identityUsing(fn () => ['id' => 1, 'name' => 'Admin', 'email' => 'a@b.c']);
        $html = Blade::render('<x-bughub::widget />');
        $this->assertStringContainsString('https://cdn.jsdelivr.net/gh/amirgaber-dev/bughub-web@v0.2.0/dist/bughub.iife.js', $html);
        $this->assertStringContainsString('data-bughub-open', $html);
        preg_match('/BugHubConfig = (\{.*?\});<\/script>/s', $html, $m);
        $cfg = json_decode($m[1], true);
        $this->assertSame('demo', $cfg['project']);
        $this->assertTrue(Signature::valid((string) $cfg['timestamp'], $cfg['signature'], $cfg['identity'], self::KEY, 300));
        $this->assertSame('Admin', json_decode($cfg['identity'], true)['user']['name']);
        $this->assertSame('admin', json_decode($cfg['identity'], true)['user']['type']);
        $this->assertSame('dashboard', $cfg['part']);
        $this->assertFalse($cfg['floating']);
    }

    public function test_floating_has_the_sdks_button_and_none_where_the_tag_is(): void
    {
        BugHub::identityUsing(fn () => ['id' => 1]);
        $cfg = function (string $html) {
            preg_match('/BugHubConfig = (\{.*?\});<\/script>/s', $html, $m);

            return json_decode($m[1], true);
        };
        $html = Blade::render('<x-bughub::widget floating />');
        $this->assertStringNotContainsString('<button', $html);
        $this->assertTrue($cfg($html)['floating']);
        // what .env says goes over the tag, both ways; an empty line says nothing
        foreach ([[true, true, true], ['1', true, true], [false, false, false], ['off', false, false], [null, true, false], ['', true, false]] as [$env, $floating, $plain]) {
            config(['bughub.widget.floating' => $env]);
            foreach (['<x-bughub::widget floating />' => $floating, '<x-bughub::widget />' => $plain] as $tag => $want) {
                $html = Blade::render($tag);
                $this->assertSame($want, $cfg($html)['floating'], json_encode($env) . $tag);
                $this->assertSame(! $want, str_contains($html, '<button'), json_encode($env) . $tag);
            }
        }
    }

    public function test_the_button_is_hidden_until_the_sdk_finds_a_testers_browser(): void
    {
        BugHub::identityUsing(fn () => ['id' => 1]);
        $hide = '[data-bughub-open]:not([data-bughub-enabled=true]){display:none!important}';
        $this->assertStringContainsString($hide, Blade::render('<x-bughub::widget />'));
        config(['bughub.widget.button' => false]); // the layout's own button too
        $this->assertStringContainsString($hide, Blade::render('<x-bughub::widget />'));
    }

    public function test_the_script_may_be_a_hub_path_or_another_url(): void
    {
        BugHub::identityUsing(fn () => ['id' => 1]);
        config(['bughub.widget.script' => '/web/bughub.js']);
        $this->assertStringContainsString('src="https://hub.test/web/bughub.js"', Blade::render('<x-bughub::widget />'));
        config(['bughub.widget.script' => 'http://127.0.0.1:5173/dist/bughub.iife.js', 'bughub.widget.button' => false]);
        $html = Blade::render('<x-bughub::widget />');
        $this->assertStringContainsString('src="http://127.0.0.1:5173/dist/bughub.iife.js"', $html);
        $this->assertStringNotContainsString('<button', $html);
    }

    public function test_the_pages_own_blade_file_goes_to_the_sdk(): void
    {
        BugHub::identityUsing(fn () => ['id' => 1]);
        $base = $this->app->basePath();
        $dir = realpath(sys_get_temp_dir()) . '/bughub-' . uniqid();
        mkdir("$dir/resources/views/orders", 0777, true);
        file_put_contents("$dir/resources/views/layout.blade.php", '<x-bughub::widget />@yield("content")');
        file_put_contents("$dir/resources/views/orders/index.blade.php", '@extends("layout") @section("content") @include("orders.row") @endsection');
        file_put_contents("$dir/resources/views/orders/row.blade.php", 'row');
        file_put_contents("$dir/resources/views/home.blade.php", '@extends("layout")');
        $this->app->setBasePath($dir);
        view()->addLocation("$dir/resources/views");
        \Illuminate\Support\Facades\Route::get('/orders', fn () => view('orders.index'));
        \Illuminate\Support\Facades\Route::get('/home', fn () => view('home'));
        $orders = $this->widgetConfig($this->get('/orders')->getContent());
        $home = $this->widgetConfig($this->get('/home')->getContent()); // the same worker, the next request
        $this->app->setBasePath($base);
        $this->assertSame('resources/views/orders/index.blade.php', $orders['view']);
        $this->assertSame('resources/views/home.blade.php', $home['view']);
    }

    public function test_the_commit_and_the_page_route_go_to_the_sdk(): void
    {
        BugHub::identityUsing(fn () => ['id' => 1]);
        config(['bughub.widget.commit' => 'abc1234', 'bughub.widget.trace_urls' => ['https://api.example.test']]);
        \Illuminate\Support\Facades\Route::get('/admin/orders', [\AmirGaberDev\BugHub\Tests\Fixtures\OrdersController::class, 'index'])->name('admin.orders.index');
        // the controller's file is given relative to the project (here the package plays the project)
        $base = $this->app->basePath();
        $this->app->setBasePath(dirname(__DIR__, 2));
        $cfg = $this->widgetConfig($this->get('/admin/orders')->getContent());
        $this->app->setBasePath($base);
        $this->assertSame('abc1234', $cfg['commit']);
        $this->assertSame(['https://api.example.test'], $cfg['trace_urls']);
        $this->assertSame('admin.orders.index', $cfg['route']);
        $this->assertSame('OrdersController@index', $cfg['action']);
        $this->assertSame('tests/Fixtures/OrdersController.php', $cfg['file']);
    }

    public function test_the_commit_falls_back_to_the_last_deployed_sha(): void
    {
        $file = sys_get_temp_dir() . '/bughub-widget-' . uniqid() . '.sha';
        file_put_contents($file, "0123456789abcdef0123456789abcdef01234567\n");
        config(['bughub.widget.commit' => null, 'bughub.deploy.state_file' => $file]);
        $this->assertSame('0123456789abcdef0123456789abcdef01234567', \AmirGaberDev\BugHub\View\Components\Widget::commit());
        unlink($file);
    }

    private function widgetConfig(string $html): array
    {
        preg_match('/BugHubConfig = (\{.*?\});<\/script>/s', $html, $m);

        return json_decode($m[1] ?? '{}', true);
    }

    public function test_an_identity_without_id_shows_nothing(): void
    {
        BugHub::identityUsing(fn () => ['name' => 'No id']);
        $this->assertSame('', trim(Blade::render('<x-bughub::widget />')));
    }

    public function test_switch_off(): void
    {
        BugHub::identityUsing(fn () => ['id' => 1]);
        BugHub::showWidgetUsing(fn () => false);
        $this->assertSame('', trim(Blade::render('<x-bughub::widget />')));
    }

    public function test_project_config_overrides_one_key_of_a_group_and_keeps_the_other_defaults(): void
    {
        // the project's config file only sets listen_notifications; push_log.enabled and keep_days stay from the package
        $this->assertTrue(config('bughub.push_log.enabled'));
        $this->assertSame(3, config('bughub.push_log.keep_days'));
    }

    public function test_under_a_csp_nonce_the_widget_has_no_inline_style_and_carries_the_nonce(): void
    {
        BugHub::identityUsing(fn () => ['id' => 1]);
        $html = Blade::render('<x-bughub::widget />');
        $this->assertStringNotContainsString(' style="', $html);
        $this->assertStringNotContainsString('nonce=', $html);

        if (! method_exists(\Illuminate\Foundation\Vite::class, 'useCspNonce')) {
            $this->markTestSkipped('Laravel before 9.19 has no Vite nonce');
        }
        app(\Illuminate\Foundation\Vite::class)->useCspNonce('n0nce123');
        $html = Blade::render('<x-bughub::widget />');
        $this->assertSame(4, substr_count($html, 'nonce="n0nce123"'));   // two <style>, the config <script>, the SDK <script>
        preg_match('/BugHubConfig = (\{.*?\});<\/script>/s', $html, $m);
        $cfg = json_decode($m[1], true);
        $this->assertSame('n0nce123', $cfg['nonce']);
        $this->assertTrue($cfg['strict_csp']);
    }
}
