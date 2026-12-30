<?php

use Illuminate\Support\Facades\Route;
use Laragento\NovaPoshta\Http\NovaPoshtaController;

Route::controller(NovaPoshtaController::class)->prefix('nova-poshta')->middleware('throttle:120,1,nova-poshta')->group(function () {
    Route::get('cities', 'cities')->name('nova-poshta.cities');
    Route::get('branches', 'branches')->name('nova-poshta.branches');
});
