<?php

use App\Http\Controllers\Apps\AttendanceController;
use Illuminate\Support\Facades\Route;

// Required by routes/web.php inside its /dashboard group, so the prefix and `auth` apply (REQ-015).

Route::post('attendance/clock-in', [AttendanceController::class, 'clockIn'])->middleware('permission:attendance-clock')->name('attendance.clock-in');
Route::post('attendance/clock-out', [AttendanceController::class, 'clockOut'])->middleware('permission:attendance-clock')->name('attendance.clock-out');
Route::get('attendance/mine', [AttendanceController::class, 'mine'])->middleware('permission:attendance-clock')->name('attendance.mine');
