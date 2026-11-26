<?php

use Illuminate\Support\Facades\Route;
use HelzerX\Broadcast\Http\Controllers\Api\PluginController;
use HelzerX\Broadcast\Http\Middleware\VerifyHelzerXPluginAuth;

Route::prefix('api/helzerx/v1/plugin')
    ->name('api.helzerx.plugin.')
    ->middleware([VerifyHelzerXPluginAuth::class])
    ->group(function () {
        Route::post('/register', [PluginController::class, 'register'])
            ->middleware('throttle:hx-plugin-register')
            ->name('register');

        Route::get('/stream', [PluginController::class, 'stream'])
            ->middleware('throttle:hx-plugin-stream')
            ->name('stream');

        Route::get('/poll', [PluginController::class, 'poll'])
            ->middleware('throttle:hx-plugin-poll')
            ->name('poll');

        Route::post('/ack', [PluginController::class, 'ack'])
            ->middleware('throttle:hx-plugin-ack')
            ->name('ack');

        Route::post('/heartbeat', [PluginController::class, 'heartbeat'])
            ->middleware('throttle:hx-plugin-heartbeat')
            ->name('heartbeat');
    });
