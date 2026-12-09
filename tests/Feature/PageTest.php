<?php

namespace AmirGaberDev\BugHub\Tests\Feature;

use AmirGaberDev\BugHub\BugHub;
use AmirGaberDev\BugHub\Support\Signature;
use AmirGaberDev\BugHub\Tests\TestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

class PageTest extends TestCase
{
    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('bughub.page.enabled', true);
        $app['config']->set('bughub.page.middleware', ['web']);
        $app['config']->set('bughub.page.layout', 'bughub::layout');
    }

    private function fakeHub(): void
    {
        Http::fake([
            'hub.test/api/server/v1/reports?*' => Http::response(['data' => [['id' => 5, 'title' => 'Crash on pay', 'status' => 'open', 'part' => 'backend', 'app' => 'user', 'platform' => 'android', 'created_at' => '2026-12-01T10:00:00Z']]]),
            'hub.test/api/server/v1/reports/5/*' => Http::response(['data' => ['id' => 5]]),
            'hub.test/api/server/v1/reports/5' => Http::response(['data' => [
                'id' => 5, 'title' => 'Crash on pay', 'status' => 'open', 'part' => 'backend', 'app' => 'user', 'platform' => 'android', 'app_build' => '12',
                'reporter' => ['name' => 'Sara', 'phone' => '05****11'], 'steps' => 'tap pay', 'files' => [['url' => '/api/server/v1/files/5/1?signature=x', 'mime' => 'image/png', 'name' => 'a.png']],
                'enrichment' => ['server_logs' => 'ERROR boom user_id: 7', 'pushes' => [['type' => 'trip_started']]],
                'messages' => [['id' => 1, 'author' => 'tester', 'admin' => null, 'body' => 'hello', 'created_at' => '2026-12-01T10:00:00Z']],
            ]]),
        ]);
    }

    public function test_off_by_default_returns_404(): void
    {
        config(['bughub.page.enabled' => false]);
        $this->get('/bughub-reports')->assertStatus(404);
    }

    public function test_switch_closure_and_authorizer(): void
    {
        config(['bughub.page.enabled' => false]);
        $this->fakeHub();
        BugHub::pageEnabledUsing(fn () => true);
        $this->get('/bughub-reports')->assertOk();
        BugHub::authorizePageUsing(fn () => false);
        $this->get('/bughub-reports')->assertStatus(403);
    }

    public function test_list_and_detail_render_hub_data(): void
    {
        $this->fakeHub();
        $this->get('/bughub-reports?status=open')->assertOk()->assertSee('Crash on pay');
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'status=open'));
        $this->get('/bughub-reports/5')->assertOk()->assertSee('ERROR boom')->assertSee('hello')->assertSee('https://hub.test/api/server/v1/files/5/1?signature=x', false);
    }

    public function test_reply_and_status_post_signed_to_the_hub(): void
    {
        $this->fakeHub();
        $this->post('/bughub-reports/5/reply', ['body' => 'on it'])->assertRedirect('/bughub-reports/5');
        $this->post('/bughub-reports/5/status', ['status' => 'closed', 'reason' => 'dup'])->assertRedirect('/bughub-reports/5');
        Http::assertSent(function (Request $r) {
            if (! str_ends_with($r->url(), '/reports/5/reply')) {
                return false;
            }

            return $r->header('X-BugHub-Signature')[0] === Signature::forRequest($r->header('X-BugHub-Timestamp')[0], 'POST', '/api/server/v1/reports/5/reply', $r->body(), self::KEY) && json_decode($r->body(), true)['body'] === 'on it';
        });
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/reports/5/status') && json_decode($r->body(), true)['status'] === 'closed');
    }

    public function test_hub_down_shows_an_error_not_a_crash(): void
    {
        Http::fake(['hub.test/*' => Http::response([], 500)]);
        $this->get('/bughub-reports')->assertOk()->assertSee('HTTP 500');
    }

    public function test_arabic_page(): void
    {
        $this->fakeHub();
        app()->setLocale('ar');
        $this->get('/bughub-reports')->assertOk()->assertSee('بلاغات الاختبار');
    }

    public function test_values_are_labelled_the_part_filter_is_a_select_and_pushes_are_a_table(): void
    {
        $this->fakeHub();
        app()->setLocale('ar');
        $this->get('/bughub-reports')->assertOk()
            ->assertSee('الباك إند', false)->assertSee('تطبيق العميل', false)->assertSee('أندرويد', false)
            ->assertSee('<select name="part"', false)->assertDontSee('<input name="part"', false)
            ->assertSee('bg-label-danger', false)->assertSee('في النسخة القادمة', false)->assertSee('.bh .cp-card', false);
        $html = $this->get('/bughub-reports/5')->assertOk()->getContent();
        $this->assertStringContainsString('table pushes', $html);
        $this->assertStringContainsString('عرض JSON', $html);
        $this->assertStringNotContainsString('>backend<', $html);
        $this->assertStringContainsString('dir="rtl"', $html);
        app()->setLocale('en');
        $this->get('/bughub-reports')->assertSee('Customer app', false)->assertSee('dir="ltr"', false);
    }

    public function test_parts_and_labels_come_from_the_hub_meta(): void
    {
        \Illuminate\Support\Facades\Cache::flush();
        Http::fake([
            'hub.test/api/server/v1/meta' => Http::response(['data' => [
                'parts' => ['android', 'ios', 'backend'],
                'apps' => ['user'],
                'labels' => ['ar' => ['part_names' => ['android' => 'أندرويد-هب', 'ios' => 'آيفون', 'backend' => 'الباك'], 'status' => ['awaiting' => 'في النسخة القادمة']],
                             'en' => ['part_names' => ['android' => 'Android hub'], 'status' => ['awaiting' => 'In the next release']]],
            ]]),
            'hub.test/api/server/v1/reports?*' => Http::response(['data' => []]),
        ]);
        app()->setLocale('ar');
        $this->get('/bughub-reports')->assertOk()
            ->assertSee('أندرويد-هب', false)->assertSee('آيفون', false)->assertSee('الباك', false)
            ->assertDontSee('value="web"', false)->assertSee('في النسخة القادمة', false);
    }
}
