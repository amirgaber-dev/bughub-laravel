<?php

use AmirGaberDev\BugHub\Http\Controllers\HubController;
use AmirGaberDev\BugHub\Http\Middleware\VerifyHubSignature;
use Illuminate\Support\Facades\Route;

Route::prefix(config('bughub.route_prefix', 'bughub'))
    ->middleware(array_merge((array) config('bughub.route_middleware', []), [VerifyHubSignature::class]))
    ->group(function () {
        Route::post('enrich', [HubController::class, 'enrich'])->name('bughub.hub.enrich');
        Route::post('notify', [HubController::class, 'notify'])->name('bughub.hub.notify');
    });
