<?php

use App\Http\Controllers\AnalysisController;
use App\Http\Controllers\PlayerController;
use Illuminate\Support\Facades\Route;

Route::post('/analyses', [AnalysisController::class, 'store'])->middleware('throttle:5,1,analysis-create:');
Route::get('/analyses/{analysis}', [AnalysisController::class, 'show'])->middleware('throttle:60,1,api-read:');

Route::get('/players/lookup', [PlayerController::class, 'lookup'])->middleware('throttle:60,1,api-read:');
Route::get('/players/{player}', [PlayerController::class, 'show'])->middleware('throttle:60,1,api-read:');
Route::get('/players/{player}/analyses', [PlayerController::class, 'analyses'])->middleware('throttle:60,1,api-read:');
