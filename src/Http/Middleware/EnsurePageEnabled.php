<?php

namespace AmirGaberDev\BugHub\Http\Middleware;

use AmirGaberDev\BugHub\BugHub;
use Closure;
use Illuminate\Http\Request;

/** The in-project page: 404 while it is off, 403 for who may not open it. */
class EnsurePageEnabled
{
    public function handle(Request $request, Closure $next)
    {
        abort_unless(BugHub::pageEnabled(), 404);
        abort_unless(BugHub::pageAuthorized($request), 403);

        return $next($request);
    }
}
