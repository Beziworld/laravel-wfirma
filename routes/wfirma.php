<?php

declare(strict_types=1);

use Beziworld\WFirma\Http\Controllers\WebhookController;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Route;

$middleware = Config::get('wfirma.webhooks.middleware', []);

Route::match(['GET', 'POST'], (string) Config::get('wfirma.webhooks.path', 'wfirma/webhook'), WebhookController::class)
    ->middleware(is_array($middleware) ? $middleware : [])
    ->name('wfirma.webhook');
