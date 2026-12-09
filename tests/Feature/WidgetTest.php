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
        $this->assertStringContainsString('https://hub.test/web/bughub.js', $html);
        preg_match('/BugHubConfig = (\{.*?\});<\/script>/s', $html, $m);
        $cfg = json_decode($m[1], true);
        $this->assertSame('demo', $cfg['project']);
        $this->assertTrue(Signature::valid((string) $cfg['timestamp'], $cfg['signature'], $cfg['identity'], self::KEY, 300));
        $this->assertSame('Admin', json_decode($cfg['identity'], true)['user']['name']);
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
