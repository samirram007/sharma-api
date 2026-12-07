<?php

namespace Modules\Voucher\Contracts;

use App\Support\Contracts\BaseServiceInterface;
use Illuminate\Database\Eloquent\Collection;
use Modules\Voucher\Models\Voucher;

interface VoucherServiceInterface extends BaseServiceInterface
{
    /**
     * @param  int|null  $fiscalYearId  Override the user's assigned fiscal
     *                                  year scope (defaults to it).
     */
    public function getByModule(string $module, ?int $fiscalYearId = null): Collection;

    public function getByVoucherType(int $voucherTypeId): Collection;

    public function getPreviousYearClosingStock(): array;

    public function getOpeningStockVoucherType(): array;

    public function attachLedgerInfo(Voucher $voucher): Voucher;

    /**
     * What voiding the voucher would affect: accounting lines, stock journal
     * entries, voucher references (both directions) and blocking vouchers.
     */
    public function previewVoid(int $id): array;

    /**
     * Void (cancel) a voucher: reverse its accounting and stock effects, mark
     * it `void` and keep the row for the audit trail. With `cascade` set, the
     * live vouchers referencing it are voided first.
     */
    public function voidVoucher(int $id, array $data = []): Voucher;

    /**
     * Bulk variant of attachLedgerInfo() for list responses: computes party
     * ledger, transaction ledger, amount and payment status for a whole
     * collection with a handful of grouped queries instead of the per-voucher
     * N+1 (4 ledger sums + 2-4 payment queries each).
     */
    public function attachListInfo(Collection $vouchers): Collection;
}
