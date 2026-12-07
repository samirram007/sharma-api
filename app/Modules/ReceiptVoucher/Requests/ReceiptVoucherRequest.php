<?php

namespace Modules\ReceiptVoucher\Requests;

use Illuminate\Support\Str;
use Modules\Voucher\Requests\VoucherRequest;

/**
 * Request for the shared manual-voucher endpoint (`/receipt_vouchers`).
 *
 * Every hand-entered voucher screen (receipt, payment, journal, contra, debit
 * note, credit note, reversing journal, …) posts here, and those forms use the
 * camelCase contract of the API responses. The voucher pipeline and the
 * database work in snake_case, so the payload is normalised before the voucher
 * rules run: `voucherEntries[].accountLedgerId` becomes
 * `voucher_entries[].account_ledger_id`, `stockJournal.*` becomes
 * `stock_journal.*`, and so on.
 */
class ReceiptVoucherRequest extends VoucherRequest
{
    protected function prepareForValidation(): void
    {
        $this->replace($this->toSnakeCaseKeys($this->all()));
    }

    /**
     * Recursively snake_case the payload keys, leaving list keys untouched.
     *
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    protected function toSnakeCaseKeys(array $data): array
    {
        $normalised = [];

        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $value = $this->toSnakeCaseKeys($value);
            }

            $normalised[is_string($key) ? Str::snake($key) : $key] = $value;
        }

        return $normalised;
    }
}
