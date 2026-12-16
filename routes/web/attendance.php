<?php

use App\Http\Controllers\Apps\AttendanceController;
use App\Http\Controllers\Apps\AttendanceEntryController;
use App\Http\Controllers\Apps\AttendanceRosterController;
use App\Http\Controllers\Apps\AttendanceSummaryController;
use Illuminate\Support\Facades\Route;

// Required by routes/web.php inside its /dashboard group, so the prefix and `auth` apply (REQ-015).

Route::post('attendance/clock-in', [AttendanceController::class, 'clockIn'])->middleware('permission:attendance-clock')->name('attendance.clock-in');
Route::post('attendance/clock-out', [AttendanceController::class, 'clockOut'])->middleware('permission:attendance-clock')->name('attendance.clock-out');
Route::get('attendance/mine', [AttendanceController::class, 'mine'])->middleware('permission:attendance-clock')->name('attendance.mine');

Route::get('attendance/roster', [AttendanceRosterController::class, 'index'])->middleware('permission:attendance-roster-manage|attendance-clock')->name('attendance.roster.index');
Route::put('attendance/roster', [AttendanceRosterController::class, 'save'])->middleware('permission:attendance-roster-manage')->name('attendance.roster.save');
Route::delete('attendance/roster', [AttendanceRosterController::class, 'clear'])->middleware('permission:attendance-roster-manage')->name('attendance.roster.clear');

Route::get('attendance/entries', [AttendanceEntryController::class, 'index'])->middleware('permission:attendance-manage')->name('attendance.entries.index');
Route::post('attendance/entries', [AttendanceEntryController::class, 'store'])->middleware('permission:attendance-manage')->name('attendance.entries.store');
Route::put('attendance/entries/{entry}', [AttendanceEntryController::class, 'update'])->middleware('permission:attendance-manage')->name('attendance.entries.update');
Route::post('attendance/entries/{entry}/void', [AttendanceEntryController::class, 'void'])->middleware('permission:attendance-manage')->name('attendance.entries.void');

Route::get('attendance/summary', [AttendanceSummaryController::class, 'index'])->middleware('permission:attendance-manage')->name('attendance.summary.index');
