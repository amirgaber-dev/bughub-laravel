<?php

namespace AmirGaberDev\BugHub\View\Components;

use AmirGaberDev\BugHub\BugHub;
use AmirGaberDev\BugHub\Support\Signature;
use Illuminate\View\Component;

/**
 * <x-bughub::widget /> — the report button of the admin layout. It loads the web SDK (amirgaber-dev/bughub-web) with
 * the identity of the signed-in admin, signed here with the server key, so the page needs no app key and the hub
 * knows who reports. The SDK then records the page's errors, failed requests, steps and screenshots.
 */
class Widget extends Component
{
    public bool $show = false;

    public bool $button = true;

    public array $config = [];

    public string $script = '';

    public string $label = '';

    public function __construct()
    {
        $identity = BugHub::widgetVisible() ? BugHub::identity() : null;
        if (! $identity || ! isset($identity['id'])) {
            return;
        }
        $identity += ['type' => 'admin'];
        $ts = (string) time();
        $payload = json_encode(['project' => config('bughub.project'), 'user' => $identity, 'ts' => (int) $ts, 'lang' => app()->getLocale()], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $hub = rtrim((string) config('bughub.hub_url'), '/');
        $script = (string) config('bughub.widget.script');
        $this->show = true;
        $this->button = (bool) config('bughub.widget.button', true);
        $this->script = preg_match('#^(https?:)?//#i', $script) ? $script : $hub . '/' . ltrim($script, '/');
        $this->label = config('bughub.widget.label') ?: __('bughub::messages.widget_button');
        $this->config = array_filter([
            'hub'       => $hub,
            'project'   => config('bughub.project'),
            'identity'  => $payload,
            'signature' => Signature::forBody($ts, $payload, (string) config('bughub.server_key')),
            'timestamp' => (int) $ts,
            'label'     => $this->label,
            'lang'      => app()->getLocale(),
            'dir'       => app()->getLocale() === 'ar' ? 'rtl' : 'ltr',
            'part'      => config('bughub.widget.part', 'dashboard'),
            'variant'   => config('bughub.widget.variant', 'dashboard'),
            'floating'  => (bool) config('bughub.widget.floating', false),
            'primary'   => config('bughub.widget.primary'),
        ], fn ($v) => $v !== null);
    }

    public function render()
    {
        return view('bughub::widget');
    }
}
