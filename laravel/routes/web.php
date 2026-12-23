<?php

use App\Http\Controllers\IncidentController;
use App\Http\Controllers\SessionController;
use Illuminate\Support\Facades\Route;

Route::get('/sign-in', [SessionController::class, 'create'])->name('login');
Route::post('/sign-in', [SessionController::class, 'store']);

Route::middleware('auth')->group(function () {
    Route::get('/', [IncidentController::class, 'index']);
    Route::get('/incidents/{incident}', [IncidentController::class, 'show'])->whereNumber('incident');
    Route::post('/incidents/{incident}/resolve', [IncidentController::class, 'resolve'])->whereNumber('incident');
    Route::post('/sign-out', [SessionController::class, 'destroy']);
});
