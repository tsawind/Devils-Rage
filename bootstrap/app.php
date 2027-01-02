<?php

declare(strict_types=1);

use App\Exception\ExceptionHandler;
use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\OnlyOnThisPc;
use App\Http\Middleware\UseWindowDriver;
use App\Http\Middleware\ThrottlePerRoute;
use App\Http\Middleware\TrackUserActivityMiddleware;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
        then: function (): void {
            // 1 Jan 2027: the mapper on a pilot's own PC: what its desktop app tells it.
            if (config('local.enabled')) {
                Route::middleware('web')->group(__DIR__.'/../routes/local.php');
            }
            if (app()->environment(['local', 'testing'])) {
                Route::middleware('web')->group(__DIR__.'/../routes/debug.php');
            }
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->encryptCookies(except: ['appearance', 'announcement_dismissed', 'layout', 'sort_preferences']);

        $middleware->alias(['throttle' => ThrottlePerRoute::class]);

        $middleware->prepend(OnlyOnThisPc::class);

        $middleware->web(append: [
            HandleAppearance::class,
            UseWindowDriver::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
            TrackUserActivityMiddleware::class,
        ]);
    })
    ->withExceptions(new ExceptionHandler)->create();
