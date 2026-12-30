<?php

use Illuminate\Support\Facades\Route;
use Laragento\OneClick\Http\OneClickController;

Route::controller(OneClickController::class)->prefix('one-click')->group(function () {
    Route::get('/', 'show')->name('one-click');
    Route::post('/', 'place')->middleware('throttle:10,1,one-click')->name('one-click.place');
    Route::post('add', 'add')->middleware('throttle:60,1,one-click-add')->name('one-click.add');
});
