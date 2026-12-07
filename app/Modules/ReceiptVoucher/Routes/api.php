<?php

use Illuminate\Support\Facades\Route;
use Modules\ReceiptVoucher\Controllers\Api\ReceiptVoucherController;

Route::apiResource('receipt_vouchers', ReceiptVoucherController::class)->middleware(['jwt.cookies']);

Route::get('freight_receipt_vouchers/{freight_id}', [ReceiptVoucherController::class, 'freightReceiptVouchers'])
    ->middleware(['jwt.cookies']);

Route::post('freight_receipt_vouchers', [ReceiptVoucherController::class, 'storeFreightReceiptVoucher'])
    ->middleware(['jwt.cookies']);

Route::match(['put', 'patch'], 'freight_receipt_vouchers/{receipt_id}', [ReceiptVoucherController::class, 'updateFreightReceiptVoucher'])
    ->middleware(['jwt.cookies']);
