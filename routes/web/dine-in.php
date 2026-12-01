<?php

use App\Http\Controllers\Apps\DineAreaController;
use App\Http\Controllers\Apps\DineOrderController;
use App\Http\Controllers\Apps\DineReservationController;
use App\Http\Controllers\Apps\DineTableController;
use App\Http\Controllers\Apps\TableBillController;
use Illuminate\Support\Facades\Route;

// Required by routes/web.php inside its /dashboard group, so the prefix and `auth` apply.

// dine-in areas
Route::get('/dine-areas', [DineAreaController::class, 'index'])->middleware('permission:dine-tables-access')->name('dine-areas.index');
Route::post('/dine-areas', [DineAreaController::class, 'store'])->middleware('permission:dine-tables-create')->name('dine-areas.store');
Route::match(['put', 'patch'], '/dine-areas/{dine_area}', [DineAreaController::class, 'update'])->middleware('permission:dine-tables-update')->name('dine-areas.update');
Route::delete('/dine-areas/{dine_area}', [DineAreaController::class, 'destroy'])->middleware('permission:dine-tables-delete')->name('dine-areas.destroy');

// dine-in tables
Route::get('/dine-tables', [DineTableController::class, 'index'])->middleware('permission:dine-tables-access')->name('dine-tables.index');
Route::post('/dine-tables', [DineTableController::class, 'store'])->middleware('permission:dine-tables-create')->name('dine-tables.store');
Route::patch('/dine-tables/{dineTable}', [DineTableController::class, 'update'])->middleware('permission:dine-tables-update')->name('dine-tables.update');
Route::delete('/dine-tables/{dineTable}', [DineTableController::class, 'destroy'])->middleware('permission:dine-tables-delete')->name('dine-tables.destroy');
Route::get('/dine-tables/{dineTable}/qr', [DineTableController::class, 'qr'])->middleware('permission:dine-tables-access')->name('dine-tables.qr');

// dine-in orders
Route::get('/dine-orders', [DineOrderController::class, 'index'])->middleware('permission:dine-orders-access')->name('dine-orders.index');
Route::post('/dine-orders/{dineOrder}/accept', [DineOrderController::class, 'accept'])->middleware('permission:dine-orders-process')->name('dine-orders.accept');
Route::post('/dine-orders/{dineOrder}/prepare', [DineOrderController::class, 'prepare'])->middleware('permission:dine-orders-prepare')->name('dine-orders.prepare');
Route::post('/dine-orders/{dineOrder}/ready', [DineOrderController::class, 'ready'])->middleware('permission:dine-orders-prepare')->name('dine-orders.ready');
Route::post('/dine-orders/{dineOrder}/serve', [DineOrderController::class, 'serve'])->middleware('permission:dine-orders-handover')->name('dine-orders.serve');
Route::post('/dine-orders/{dineOrder}/pay', [DineOrderController::class, 'pay'])->middleware(['permission:dine-orders-process', 'active_shift'])->name('dine-orders.pay');
Route::post('/dine-orders/{dineOrder}/reject', [DineOrderController::class, 'reject'])->middleware('permission:dine-orders-process')->name('dine-orders.reject');
// #430: move an order (and its add-ons) to another table
Route::get('/dine-orders/{dineOrder}/move-targets', [DineOrderController::class, 'moveTargets'])->middleware('permission:dine-orders-move')->name('dine-orders.move-targets');
Route::post('/dine-orders/{dineOrder}/move', [DineOrderController::class, 'move'])->middleware('permission:dine-orders-move')->name('dine-orders.move');

// dine-in table bill split (#427); split and cancel use the existing dine pay permission
Route::get('/dine/tables/{table}/bill', [TableBillController::class, 'show'])->middleware('permission:dine-orders-process')->name('dine.table-bill.show');
Route::get('/dine/tables/{table}/bill/preview', [TableBillController::class, 'preview'])->middleware('permission:dine-orders-process')->name('dine.table-bill.preview');
Route::post('/dine/tables/{table}/splits', [TableBillController::class, 'split'])->middleware(['permission:dine-orders-process', 'active_shift'])->name('dine.table-bill.split');
// #430: pay several tables' bills in one payment
Route::post('/dine/tables/{table}/pay-together', [TableBillController::class, 'payTogether'])->middleware(['permission:dine-orders-process', 'active_shift'])->name('dine.table-bill.pay-together');
// #428: the per-item assignment panel's preview, which reports the unassigned units and writes nothing.
Route::post('/dine/tables/{table}/splits/preview-items', [TableBillController::class, 'previewItems'])->middleware(['permission:dine-orders-process', 'active_shift'])->name('dine.table-bill.preview-items');
Route::delete('/dine/splits/{split}', [TableBillController::class, 'cancel'])->middleware(['permission:dine-orders-process', 'active_shift'])->name('dine.table-bill.cancel');
Route::post('/dine/splits/{split}/parts/{part}/pay', [TableBillController::class, 'payPart'])->middleware(['permission:dine-orders-process', 'active_shift'])->name('dine.table-bill.pay-part');
Route::post('/dine/splits/{split}/parts/{part}/confirm-transfer', [TableBillController::class, 'confirmTransferPart'])->middleware(['permission:transactions-confirm-payment', 'step_up', 'active_shift'])->name('dine.table-bill.confirm-transfer');
Route::post('/dine/splits/{split}/parts/{part}/cancel-transfer', [TableBillController::class, 'cancelTransferPart'])->middleware(['permission:transactions-confirm-payment', 'step_up', 'active_shift'])->name('dine.table-bill.cancel-transfer');
// #663: a transfer for several tables paid together waits for the same confirm or cancel.
Route::post('/dine/pay-together/{payment}/confirm-transfer', [TableBillController::class, 'confirmTogetherTransfer'])->middleware(['permission:transactions-confirm-payment', 'step_up', 'active_shift'])->name('dine.table-bill.confirm-together');
Route::post('/dine/pay-together/{payment}/cancel-transfer', [TableBillController::class, 'cancelTogetherTransfer'])->middleware(['permission:transactions-confirm-payment', 'step_up', 'active_shift'])->name('dine.table-bill.cancel-together');

// dine-in reservations
Route::get('/dine-reservations', [DineReservationController::class, 'index'])->middleware('permission:dine-reservations-manage')->name('dine-reservations.index');
Route::post('/dine-reservations', [DineReservationController::class, 'store'])->middleware('permission:dine-reservations-manage')->name('dine-reservations.store');
Route::patch('/dine-reservations/{dineReservation}', [DineReservationController::class, 'update'])->middleware('permission:dine-reservations-manage')->name('dine-reservations.update');
Route::post('/dine-reservations/{dineReservation}/mark', [DineReservationController::class, 'mark'])->middleware('permission:dine-reservations-manage')->name('dine-reservations.mark');
