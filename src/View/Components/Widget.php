<?php

namespace AmirGaberDev\BugHub\View\Components;

use AmirGaberDev\BugHub\BugHub;
use AmirGaberDev\BugHub\Support\Signature;
use Illuminate\View\Component;

/** <x-bughub::widget /> — loads the hub's web library with the signed identity of the signed-in admin. */
class Widget extends Component
{
    public bool $show = false;

    public array $config = [];

    public string $script = '';

    public string $label = '';

    public function __construct()
    {
        $identity = BugHub::widgetVisible() ? BugHub::identity() : null;
        if (! $identity) {
            return;
        }
        $ts = (string) time();
        $payload = json_encode(['project' => config('bughub.project'), 'user' => $identity, 'ts' => (int) $ts, 'lang' => app()->getLocale()], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $hub = rtrim((string) config('bughub.hub_url'), '/');
        $this->show = true;
        $this->script = $hub . '/' . ltrim((string) config('bughub.widget.script'), '/');
        $this->label = config('bughub.widget.label') ?: __('bughub::messages.widget_button');
        $this->config = [
            'hub'       => $hub,
            'project'   => config('bughub.project'),
            'identity'  => $payload,
            'signature' => Signature::forBody($ts, $payload, (string) config('bughub.server_key')),
            'timestamp' => (int) $ts,
            'label'     => $this->label,
            'dir'       => app()->getLocale() === 'ar' ? 'rtl' : 'ltr',
        ];
    }

    public function render()
    {
        return view('bughub::widget');
    }
}
