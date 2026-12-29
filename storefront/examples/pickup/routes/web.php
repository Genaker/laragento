<?php

use Illuminate\Support\Facades\Route;

Route::view('pickup', 'pickup::page')->middleware('web')->name('pickup');
