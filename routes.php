<?php

use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Support\Facades\Route;
use Paymenter\Extensions\Gateways\Heleket\Heleket;

Route::post(
    '/extensions/heleket/webhook',
    [Heleket::class, 'webhook']
)->withoutMiddleware([VerifyCsrfToken::class])
 ->name('extensions.gateways.heleket.webhook');
