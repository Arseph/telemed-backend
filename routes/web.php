<?php

use Illuminate\Support\Facades\Route;

Route::get('{any?}', function() {
    return view('application');
})->where('any', '^(?!api(/|$)).*'); // an unknown /api address is a 404, not the admin page