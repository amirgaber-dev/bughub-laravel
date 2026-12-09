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
        $this->assertStringContainsString('https://cdn.jsdelivr.net/gh/amirgaber-dev/bughub-web@v0.1.0/dist/bughub.iife.js', $html);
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
}
