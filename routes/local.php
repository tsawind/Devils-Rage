<?php

declare(strict_types=1);

use App\Http\Controllers\LocalMapperController;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Route;

/*
| 1 Jan 2027: only on a pilot's own PC (config/local.php). The desktop app is the only one that
| calls these, with the key it made.
*/
Route::get('local/enter', [LocalMapperController::class, 'enter'])->name('local.enter');
Route::withoutMiddleware(PreventRequestForgery::class)->group(function (): void {
    Route::get('local/state', [LocalMapperController::class, 'state'])->name('local.state');
    Route::get('local/changes', [LocalMapperController::class, 'changes'])->name('local.changes');
    Route::post('local/pilots', [LocalMapperController::class, 'pilots'])->name('local.pilots');
    Route::post('local/report', [LocalMapperController::class, 'report'])->name('local.report');
    Route::post('local/copy', [LocalMapperController::class, 'copy'])->name('local.copy');
});
