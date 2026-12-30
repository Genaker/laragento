<?php

use Illuminate\Support\Facades\Route;
use Laragento\NovaPoshta\Http\NovaPoshtaController;

Route::controller(NovaPoshtaController::class)->prefix('nova-poshta')->group(function () {
    Route::get('cities', 'cities')->middleware('throttle:120,1,nova-poshta-cities')->name('nova-poshta.cities');
    Route::get('branches', 'branches')->middleware('throttle:120,1,nova-poshta-branches')->name('nova-poshta.branches');
});
