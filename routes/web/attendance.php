<?php

use App\Http\Controllers\Apps\AttendanceRosterController;
use Illuminate\Support\Facades\Route;

// Required by routes/web.php inside its /dashboard group, so the prefix and `auth` apply.

Route::get('attendance/roster', [AttendanceRosterController::class, 'index'])->middleware('permission:attendance-roster-manage|attendance-clock')->name('attendance.roster.index');
Route::put('attendance/roster', [AttendanceRosterController::class, 'save'])->middleware('permission:attendance-roster-manage')->name('attendance.roster.save');
Route::delete('attendance/roster', [AttendanceRosterController::class, 'clear'])->middleware('permission:attendance-roster-manage')->name('attendance.roster.clear');
