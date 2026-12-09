<?php

namespace AmirGaberDev\BugHub\Http\Middleware;

use AmirGaberDev\BugHub\Support\Signature;
use Closure;
use Illuminate\Http\Request;

/** The hub's calls: X-BugHub-Timestamp + X-BugHub-Signature = hmac-sha256("<ts>.<raw body>", server key), skew-limited. */
class VerifyHubSignature
{
    public function handle(Request $request, Closure $next)
    {
        $key = (string) config('bughub.server_key');
        $ok = config('bughub.enabled') && Signature::valid(
            (string) $request->header('X-BugHub-Timestamp'),
            (string) $request->header('X-BugHub-Signature'),
            $request->getContent(),
            $key,
            (int) config('bughub.clock_skew', 300),
        );
        if (! $ok) {
            return response()->json(['message' => 'unauthorized'], 401);
        }

        /** @var \Illuminate\Http\Response|\Illuminate\Http\JsonResponse $response */
        $response = $next($request);
        // the answer is signed the same way: the hub refuses one that is not
        $body = (string) $response->getContent();
        $ts = (string) time();
        $response->headers->set('X-BugHub-Timestamp', $ts);
        $response->headers->set('X-BugHub-Signature', Signature::forBody($ts, $body, $key));

        return $response;
    }
}
