<?php

use App\Http\Controllers\ReadyScreenPublicController;
use Illuminate\Support\Facades\Route;

// The order-ready screen's poll (REQ-012). Registered outside the `web` group (bootstrap/app.php): a screen asks every
// few seconds and must not write a session or set a cookie each time. Its page is in routes/web.php.
Route::get('/layar/{token}/state', [ReadyScreenPublicController::class, 'state'])->name('ready-screen.state');
