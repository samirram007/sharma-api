<?php

use Illuminate\Support\Facades\Route;
use Modules\StockSummary\Controllers\Api\StockSummaryController;

// Route::apiResource('stock_summaries', StockSummaryController::class)->middleware(['jwt.cookies']);

Route::group(['middleware' => ['jwt.cookies']], function () {
    //
    Route::get('/stock_summaries/closing_stock', [StockSummaryController::class, 'closing_stock']);
    Route::get('/stock_summaries/stock_in_hand', [StockSummaryController::class, 'stock_in_hand']);
    Route::get('/stock_summaries/stock_in_hand_item_wise', [StockSummaryController::class, 'stock_in_hand_item_wise']);
    Route::get('/stock_summaries/stock_in_hand_zone_wise', [StockSummaryController::class, 'stock_in_hand_zone_wise']);
    Route::get('/stock_summaries/stock_in_hand_godown_wise', [StockSummaryController::class, 'stock_in_hand_godown_wise']);
    Route::get('/stock_summaries/stock_in_hand_voucher_wise', [StockSummaryController::class, 'stock_in_hand_voucher_wise']);
    Route::get('/stock_summaries/running_balance', [StockSummaryController::class, 'runningBalanceItems']);
    Route::get('/stock_summaries/running_balance/{item_id}', [StockSummaryController::class, 'runningBalanceDetail']);
    Route::get('/stock_summaries/running_balance_godowns', [StockSummaryController::class, 'runningBalanceGodowns']);
    Route::get('/stock_summaries/running_balance_godowns/{godown_id}', [StockSummaryController::class, 'godownRunningBalanceItems']);
    Route::get('/stock_summaries/net_stock', [StockSummaryController::class, 'net_stock']);
    Route::get('/stock_summaries/opening_stock', [StockSummaryController::class, 'opening_stock']);
    Route::get('/stock_summaries/batch_list', [StockSummaryController::class, 'batch_list']);
    Route::get('/stock_summaries/batch_movements', [StockSummaryController::class, 'batch_movements']);
    Route::get('/stock_summaries/batch_lifeline', [StockSummaryController::class, 'batch_lifeline']);
    Route::get('/stock_summaries/missing_opening_voucher_batches', [StockSummaryController::class, 'missing_opening_voucher_batches']);

    // Stock Report (weekly / monthly) — its own menu permission so it can be
    // granted independently of the other stock reports.
    Route::get('/stock_summaries/periodic_stock_report', [StockSummaryController::class, 'periodic_stock_report'])
        ->middleware('feature.permission:STOCK_PERIODIC_REPORT_MENU_VIEW');
    Route::get('/stock_summaries/periodic_stock_report_options', [StockSummaryController::class, 'periodic_stock_report_options'])
        ->middleware('feature.permission:STOCK_PERIODIC_REPORT_MENU_VIEW');
    Route::get('/stock_summaries/purchase_order_outstanding', [StockSummaryController::class, 'purchase_order_outstanding']);
    Route::get('/stock_summaries/saleble_stock', [StockSummaryController::class, 'saleble_stock']);
    Route::get('/stock_summaries/sales_order_outstanding', [StockSummaryController::class, 'sales_order_outstanding']);

});
