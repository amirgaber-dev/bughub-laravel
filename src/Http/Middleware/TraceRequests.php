<?php

namespace AmirGaberDev\BugHub\Http\Middleware;

use AmirGaberDev\BugHub\Support\RequestRecorder;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * `bughub.trace`: reads the app's `X-BugHub-Trace` header, puts it in the log context of the request and records the
 * request (see RequestRecorder). It never throws into the host app.
 */
class TraceRequests
{
    public const HEADER = 'X-BugHub-Trace';

    /** `$only` = `traced`: record only requests that carry a trace id (the `web` group: not every page view). */
    public function handle(Request $request, Closure $next, ?string $only = null)
    {
        if (! config('bughub.enabled') || ! config('bughub.request_log.enabled')) {
            return $next($request);
        }
        if ($only === 'traced' && RequestRecorder::cleanTraceId($request->header(self::HEADER)) === null) {
            return $next($request);
        }
        $recorder = null;
        try {
            $trace = RequestRecorder::cleanTraceId($request->header(self::HEADER));
            if ($trace !== null) {
                Log::withContext(['bughub_trace' => $trace]);
            }
            $recorder = RequestRecorder::begin($trace);
            $request->attributes->set('bughub.recorder', $recorder);
        } catch (Throwable $e) {
            report($e);
        }

        try {
            return $next($request);
        } catch (Throwable $e) {
            try {
                $recorder?->exception($e);
            } catch (Throwable) {
            }

            throw $e;
        }
    }

    /** After the response is sent: the request goes into the log. */
    public function terminate(Request $request, $response): void
    {
        try {
            $request->attributes->get('bughub.recorder')?->finish($request, $response);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
