<?php

namespace AmirGaberDev\BugHub\View\Components;

use AmirGaberDev\BugHub\BugHub;
use AmirGaberDev\BugHub\Support\Signature;
use Illuminate\View\Component;

/**
 * <x-bughub::widget /> — the report button of the admin layout. It loads the web SDK (amirgaber-dev/bughub-web) with
 * the identity of the signed-in admin, signed here with the server key, so the page needs no app key and the hub
 * knows who reports. The SDK then records the page's errors, failed requests, steps and screenshots.
 *
 * In a header or a menu the tag is the button, where it stands. Before </body> such a button would be under the page:
 * <x-bughub::widget floating /> shows the SDK's draggable floating button instead. BUGHUB_WIDGET_FLOATING in .env says
 * more than the tag: true floats it wherever the tag is, false puts it where the tag is.
 */
class Widget extends Component
{
    public bool $show = false;

    public bool $button = true;

    public array $config = [];

    public string $script = '';

    public string $label = '';

    /** The page's CSP nonce (Laravel's `Vite::useCspNonce()`), put on the widget's <style> and <script>. */
    public ?string $nonce = null;

    /** @param ?bool $floating the SDK's floating button in place of the one here, unless `bughub.widget.floating` says otherwise */
    public function __construct(?bool $floating = null)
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
        $floating = self::flag('floating') ?? (bool) $floating;
        $this->button = (self::flag('button') ?? true) && ! $floating;
        $this->script = preg_match('#^(https?:)?//#i', $script) ? $script : $hub . '/' . ltrim($script, '/');
        $this->label = config('bughub.widget.label') ?: __('bughub::messages.widget_button');
        $this->nonce = self::cspNonce();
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
            'floating'  => $floating,
            'primary'   => config('bughub.widget.primary'),
            // what an AI needs to find the code: the commit the server runs and the page's route and controller
            'commit'     => self::commit(),
            'version'    => config('bughub.widget.version'),
            'trace_urls' => config('bughub.widget.trace_urls'),
            // a page with a strict CSP: the SDK's own styles carry the nonce and screenshots never need an inline <style>
            'nonce'      => $this->nonce,
            'strict_csp' => $this->nonce ? true : null,
        ] + self::screen(), fn ($v) => $v !== null && $v !== '');
    }

    /** A switch of `bughub.widget`: null when it says nothing, as an empty line in .env does. */
    public static function flag(string $key): ?bool
    {
        $v = config("bughub.widget.{$key}");

        return $v === null || $v === '' ? null : filter_var($v, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
    }

    /** The CSP nonce Laravel's Vite helper hands out for this request, when the app uses one. */
    public static function cspNonce(): ?string
    {
        $class = \Illuminate\Foundation\Vite::class;
        if (! class_exists($class) || ! method_exists($class, 'cspNonce')) {
            return null;   // Laravel before 9.19
        }
        try {
            $nonce = app($class)->cspNonce();
        } catch (\Throwable) {
            return null;
        }

        return is_string($nonce) && $nonce !== '' ? $nonce : null;
    }

    /** The commit this server runs: `bughub.widget.commit`, else the last `bughub:deployed` sha, else the checkout's HEAD. */
    public static function commit(): ?string
    {
        $set = (string) config('bughub.widget.commit');
        if ($set !== '') {
            return substr($set, 0, 40);
        }
        $file = (string) config('bughub.deploy.state_file');
        if ($file !== '' && is_file($file) && preg_match('/^[0-9a-f]{7,40}$/', $sha = trim((string) @file_get_contents($file)))) {
            return $sha;
        }
        $git = rtrim((string) (config('bughub.deploy.git_path') ?: base_path()), '/') . '/.git';
        // a worktree: `.git` is a file naming its own git dir, whose refs live in the common dir
        if (is_file($git) && preg_match('/^gitdir: (.+)$/m', (string) @file_get_contents($git), $m)) {
            $git = str_starts_with($m[1], '/') ? $m[1] : dirname($git) . '/' . $m[1];
        }
        $common = is_file("$git/commondir") ? trim((string) @file_get_contents("$git/commondir")) : '';
        $common = $common === '' ? $git : (str_starts_with($common, '/') ? $common : "$git/$common");
        $head = is_file("$git/HEAD") ? trim((string) @file_get_contents("$git/HEAD")) : '';
        if (preg_match('/^[0-9a-f]{40}$/', $head)) {
            return $head;
        }
        if (! str_starts_with($head, 'ref: ')) {
            return null;
        }
        $ref = substr($head, 5);
        foreach ([$git, $common] as $dir) {
            if (is_file("$dir/$ref")) {
                return trim((string) @file_get_contents("$dir/$ref")) ?: null;
            }
            if (is_file("$dir/packed-refs") && preg_match('/^([0-9a-f]{40}) ' . preg_quote($ref, '/') . '$/m', (string) @file_get_contents("$dir/packed-refs"), $m)) {
                return $m[1];
            }
        }

        return null;
    }

    /** The page's route name, its controller action and the controller's file, so the report's screen names the code. */
    public static function screen(): array
    {
        $route = request()->route();
        if (! $route) {
            return [];
        }
        $action = $route->getActionName();
        $out = ['route' => $route->getName()];
        if ($action && $action !== 'Closure') {
            $class = str_contains($action, '@') ? strstr($action, '@', true) : $action;
            $out['action'] = class_basename($class) . (str_contains($action, '@') ? '@' . substr(strrchr($action, '@'), 1) : '');
            try {
                $file = (new \ReflectionClass($class))->getFileName();
                if ($file && str_starts_with($file, base_path())) {
                    $out['file'] = ltrim(substr($file, strlen(base_path())), '/');
                }
            } catch (\ReflectionException) {
                // a controller that is not a class
            }
        }

        $out['view'] = self::$view;

        return $out;
    }

    /** The file of the page's own view: the first one the request made (its layout and partials come after it). */
    private static ?string $view = null;

    public static function noteView(\Illuminate\View\View $view): void
    {
        $path = $view->getPath();
        if (self::$view === null && str_starts_with($path, base_path()) && ! str_contains($path, '/vendor/')) {
            self::$view = ltrim(substr($path, strlen(base_path())), '/');
        }
    }

    /** A worker that serves many requests (Octane): each one its own. */
    public static function forgetView(): void
    {
        self::$view = null;
    }

    public function render()
    {
        return view('bughub::widget');
    }
}
