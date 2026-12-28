<?php

use App\Demo\DemoController;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

Route::get('/', [DemoController::class, 'page']);
Route::get('demo/state/{reader?}', [DemoController::class, 'state'])->whereNumber('reader');
Route::get('demo/compare/{reader}', [DemoController::class, 'compare'])->whereNumber('reader');
Route::post('demo/kill', [DemoController::class, 'kill']);
Route::get('health', function () {
    DB::select('SELECT 1 FROM feeds LIMIT 1');

    return ['status' => 'ok'];
});
