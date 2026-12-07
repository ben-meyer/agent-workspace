<?php

use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return auth()->check() ? redirect()->route('home') : redirect()->route('login');
});

Route::middleware(['auth', 'active'])->group(function () {
    require __DIR__.'/workspace/collaboration.php';
    require __DIR__.'/workspace/agents.php';
    require __DIR__.'/workspace/native.php';
    require __DIR__.'/workspace/knowledge.php';
});

require __DIR__.'/settings.php';
