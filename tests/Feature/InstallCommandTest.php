<?php

namespace AmirGaberDev\BugHub\Tests\Feature;

use AmirGaberDev\BugHub\Tests\TestCase;

class InstallCommandTest extends TestCase
{
    public function test_it_prints_the_lines_to_add_and_reports_the_env_keys(): void
    {
        config(['bughub.hub_url' => 'https://hub.test', 'bughub.project' => '', 'bughub.server_key' => 'k']);

        $this->artisan('bughub:install', ['--skip-publish' => true])
            ->expectsOutputToContain('BUGHUB_URL is set')
            ->expectsOutputToContain('BUGHUB_PROJECT is missing')
            ->expectsOutputToContain('POST /bughub/enrich')
            ->expectsOutputToContain('<x-bughub::widget />')
            ->expectsOutputToContain('php artisan bughub:deployed')
            ->assertSuccessful();
    }

    public function test_it_tells_how_to_register_the_page_when_the_project_does_it(): void
    {
        config(['bughub.page.auto_register' => false]);

        $this->artisan('bughub:install', ['--skip-publish' => true])
            ->expectsOutputToContain('BugHub::pageRoutes(')
            ->assertSuccessful();
    }

    public function test_nested_snapshots_render_as_sublists_and_item_rows(): void
    {
        $html = view('bughub::partials-kv', ['data' => ['purchases' => ['count' => 2, 'recent' => [['id' => 7, 'total' => 5], ['id' => 8, 'total' => 6]], 'tags' => ['a', 'b']]]])->render();

        $this->assertStringContainsString('kv--nested', $html);
        $this->assertStringContainsString('#1', $html);
        $this->assertStringContainsString('#2', $html);
        $this->assertStringContainsString('a, b', $html);
    }
}
