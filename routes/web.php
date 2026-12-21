<?php

use Illuminate\Support\Facades\Route;

Route::get('/', fn () => response()->json(['name' => 'Zameen Dost API', 'status' => 'ok']));
