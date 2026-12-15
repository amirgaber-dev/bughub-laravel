<?php

namespace AmirGaberDev\BugHub\Support;

use AmirGaberDev\BugHub\BugHub;
use AmirGaberDev\BugHub\View\Components\Widget;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * A page that failed: its request gets a trace id (so a report finds its exception in the request log and in the hub),
 * and an HTML error page (Laravel's debug page, or the app's own) gets the report button, for the signed-in admins who
 * have the widget. An API's answer and a guest's page stay as they are.
 */
class ErrorPage
{
    /** A request that failed before the trace middleware: its row is written at the end of the request. */
    private static ?array $loose = null;

    public static function handled(RequestHandled $event): void
    {
        self::$loose = null;
        try {
            $request = $event->request;
            $response = $event->response;
            $recorder = $request->attributes->get('bughub.recorder');
            if ($recorder && $recorder->page && $recorder->failed($response->getStatusCode())) {
                $recorder->assignTrace();
            }
            if ($response->getStatusCode() < 500 || ! self::isPage($request, $response) || ! BugHub::widgetVisible() || ! BugHub::identity()) {
                return;
            }
            if (! $recorder && config('bughub.request_log.enabled')) {
                $recorder = RequestRecorder::begin(null, true);
                $request->attributes->set('bughub.recorder', $recorder);
                foreach (ExceptionReporter::pending() as $e) {
                    $recorder->exception($e);
                }
                self::$loose = [$recorder, $request, $response];
            }
            $trace = $recorder ? $recorder->assignTrace() : null;
            $button = self::button(array_filter(['method' => $request->method(), 'url' => Sanitizer::clean($request->getRequestUri()), 'status' => $response->getStatusCode(), 'trace_id' => $trace]));
            if ($button !== '') {
                $html = (string) $response->getContent();
                $response->setContent(substr_replace($html, $button, (int) strripos($html, '</body>'), 0));
                $response->headers->remove('Content-Length');
            }
        } catch (Throwable) {
            // the error page goes out as it was
        }
    }

    /** After the response. */
    public static function finish(): void
    {
        if (self::$loose) {
            [$recorder, $request, $response] = self::$loose;
            self::$loose = null;
            $recorder->finish($request, $response);
        }
    }

    private static function isPage($request, Response $response): bool
    {
        return ! $request->ajax() && ! $request->expectsJson()
            && ! $response instanceof StreamedResponse && ! $response instanceof BinaryFileResponse
            && str_contains(strtolower((string) $response->headers->get('Content-Type')), 'text/html')
            && stripos((string) $response->getContent(), '</body>') !== false;
    }

    private static function button(array $page): string
    {
        $widget = new Widget();
        if (! $widget->show) {
            return '';
        }
        // its own red button, and no floating one beside it
        $widget->button = true;
        $widget->config['floating'] = false;
        $widget->label = __('bughub::messages.widget_error_button');
        $widget->config['page'] = $page;
        $nonce = $widget->nonce ? ' nonce="' . e($widget->nonce) . '"' : '';

        return '<div class="bughub-error-page" dir="' . ($widget->config['dir'] ?? 'ltr') . '">' . view('bughub::widget', $widget->data())->render() . '</div>'
            . '<style' . $nonce . '>.bughub-error-page{position:fixed;bottom:20px;inset-inline-end:20px;z-index:2147483000;font:600 14px/1.4 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif}'
            . '.bughub-error-page .bughub-widget-button{background:#fff;color:#b42318;border:1px solid #fda29b;border-radius:999px;padding:10px 18px;box-shadow:0 6px 24px rgba(0,0,0,.28);font:inherit}</style>';
    }
}
