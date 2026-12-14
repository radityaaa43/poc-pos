<?php

use App\Http\Controllers\Apps\AgingController;
use App\Http\Controllers\Reports\AdvancedSalesInsightsController;
use App\Http\Controllers\Reports\DoublePpnReportController;
use App\Http\Controllers\Reports\KitchenSpeedReportController;
use App\Http\Controllers\Reports\KitchenUnprintedReportController;
use App\Http\Controllers\Reports\MenuSoldOutReportController;
use App\Http\Controllers\Reports\ModifierSalesReportController;
use App\Http\Controllers\Reports\ProfitReportController;
use App\Http\Controllers\Reports\QrPaymentReportController;
use App\Http\Controllers\Reports\SalesReportController;
use App\Http\Controllers\Reports\SplitBillReportController;
use App\Http\Controllers\Reports\TaxReportController;
use App\Http\Controllers\Reports\WasteReportController;
use Illuminate\Support\Facades\Route;

// Required by routes/web.php inside its /dashboard group, so the prefix and `auth` apply.

// reports
Route::get('/reports/sales', [SalesReportController::class, 'index'])->middleware('permission:reports-access')->name('reports.sales.index');
Route::get('/reports/profits', [ProfitReportController::class, 'index'])->middleware('permission:profits-access')->name('reports.profits.index');
Route::get('/reports/insights', [AdvancedSalesInsightsController::class, 'index'])->middleware('permission:reports-access')->name('reports.insights.index');
Route::get('/reports/kitchen-speed', [KitchenSpeedReportController::class, 'index'])->middleware('permission:reports-access')->name('reports.kitchen-speed.index');
Route::get('/reports/modifiers', [ModifierSalesReportController::class, 'index'])->middleware('permission:reports-access')->name('reports.modifiers.index');
Route::get('/reports/kitchen-unprinted', [KitchenUnprintedReportController::class, 'index'])->middleware('permission:reports-access')->name('reports.kitchen-unprinted.index');
Route::get('/reports/waste', [WasteReportController::class, 'index'])->middleware('permission:profits-access')->name('reports.waste.index');
Route::get('/reports/qr-payment', [QrPaymentReportController::class, 'index'])->middleware('permission:reports-access')->name('reports.qr-payment.index');
Route::get('/reports/double-ppn', [DoublePpnReportController::class, 'index'])->middleware('permission:reports-access')->name('reports.double-ppn.index');
Route::get('/reports/tax', [TaxReportController::class, 'index'])->middleware('permission:reports-access')->name('reports.tax.index');
Route::get('/reports/split-bill', [SplitBillReportController::class, 'index'])->middleware('permission:reports-access')->name('reports.split-bill.index');
Route::get('/reports/menu-sold-out', [MenuSoldOutReportController::class, 'index'])->middleware('permission:reports-access')->name('reports.menu-sold-out.index');

// aging & reminders
Route::get('/aging', [AgingController::class, 'index'])->middleware('permission:receivables-access')->name('aging.index');
