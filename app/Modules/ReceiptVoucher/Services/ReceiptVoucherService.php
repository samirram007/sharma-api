<?php

namespace Modules\ReceiptVoucher\Services;

use App\Support\Services\BaseService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Validator;
use Modules\ReceiptVoucher\Contracts\ReceiptVoucherServiceInterface;
use Modules\Voucher\Contracts\VoucherServiceInterface;
use Modules\Voucher\Facades\VoucherRepositoryFacade;
use Modules\Voucher\Models\Voucher;
use Modules\Voucher\Requests\VoucherRequest;
use Modules\VoucherEntry\Models\VoucherEntry;
use Modules\VoucherReference\Models\VoucherReference;

class ReceiptVoucherService extends BaseService implements ReceiptVoucherServiceInterface
{
    // Hand-entered vouchers live in `vouchers`; the old `receipt_vouchers`
    // scaffold table (and its model) is gone, so generic helpers use Voucher.
    protected string $modelClass = Voucher::class;

    protected array $defaultResource = [
        'voucher_type',
        'voucher_entries.account_ledger',
        'stock_journal.stock_journal_entries.rate_unit',
        'stock_journal.stock_journal_entries.stock_item.stock_unit',
        'stock_journal.stock_journal_entries.stock_item.alternate_stock_unit',
        'stock_journal.stock_journal_entries.alternate_unit',
        'stock_journal.stock_journal_entries.stock_journal_godown_entries.godown',
        'voucher_party.state',
        'voucher_party.country',
        'voucher_dispatch_detail',
        'voucher_references.reference_voucher.voucher_dispatch_detail',
        'company',
        'fiscal_year',
    ];

    public function __construct(protected VoucherServiceInterface $voucherService)
    {
        // $this->resource = ['partyLedger', 'transactionLedger'];
    }

    public function getAll(): Collection
    {
        // This endpoint is shared by every hand-entered voucher screen (receipt,
        // payment, journal, contra, reversing journal, …). `voucher_type_id`
        // narrows the list server-side so a screen only fetches its own type.
        $typeIds = $this->requestedVoucherTypeIds();

        if ($typeIds === []) {
            return $this->voucherService->getAll();
        }

        if (count($typeIds) === 1) {
            return $this->voucherService->getByVoucherType($typeIds[0]);
        }

        return $this->voucherService->getAll()
            ->filter(fn (Voucher $voucher) => in_array((int) $voucher->voucher_type_id, $typeIds, true))
            ->values();
    }

    /**
     * Voucher type ids requested by the screen: `?voucher_type_id=1009` or
     * `?voucher_type_id=1009,1003` (array input also accepted).
     *
     * @return array<int, int>
     */
    protected function requestedVoucherTypeIds(): array
    {
        $raw = request()->input('voucher_type_id');

        if ($raw === null || $raw === '') {
            return [];
        }

        $ids = is_array($raw) ? $raw : explode(',', (string) $raw);
        $ids = array_map(static fn ($id) => (int) trim((string) $id), $ids);

        return array_values(array_filter($ids, static fn (int $id) => $id > 0));
    }

    /**
     * A single voucher for the edit screen, with entries, stock journal, party
     * and references loaded — the same shape the day book's edit screens read.
     */
    public function getById(int $id): ?Voucher
    {
        return $this->voucherService->getById($id);
    }

    public function store(array $data): Voucher
    {
        return $this->voucherService->store($data);
    }

    public function update(array $data, int $id): Voucher
    {
        return $this->voucherService->update($data, $id);
    }

    public function delete(int $id): bool
    {
        return $this->voucherService->delete($id);
    }

    public function getFreightReceiptByFreightId(int $freight_id): Collection
    {
        $paymentVouchersIds = VoucherReference::where('ref_voucher_id', $freight_id)
            ->where('type', 'freight_payment')
            ->pluck('voucher_id');
        if ($paymentVouchersIds->isEmpty()) {
            // Eloquent Collection (the declared return type), not the support one.
            return new Collection;
        }
        $receiptVoucher = $this->voucherService->getAll()->whereIn('id', $paymentVouchersIds)->where('voucher_type_id', 1003);

        // dd($receiptVoucher);
        return $receiptVoucher;

        //  return Voucher::with($this->resource)->where('freight_id', $freight_id)->get();
    }

    public function storeFreightReceiptVoucher(array $data): Voucher
    {
        try {
            // return $this->voucherService->storeFreightReceiptVoucher($data);

            $refVoucherId = $data['freight_id'] ?? null;

            // A receipt settles the outstanding balance of the freight bill —
            // never more (the form clamps the amount client-side too, but the
            // API is what actually guards the ledger).
            $this->assertFreightBalance((int) $refVoucherId, (float) $data['amount']);

            $paymentVoucher = VoucherReference::where('ref_voucher_id', $refVoucherId)
                ->where('type', 'freight_payment')
                ->first();

            $refVoucherData = [
                'ref_voucher_id' => $refVoucherId,
                'type' => 'freight_payment',
            ];
            //   dd($refVoucherData);
            // voucher create
            $voucherEntries = [
                [
                    'entry_order' => 1,
                    'account_ledger_id' => $data['transaction_ledger_id'],
                    'debit' => $data['amount'],
                    'credit' => 0,
                ],
                [
                    'entry_order' => 2,
                    'account_ledger_id' => $data['party_ledger_id'],
                    'debit' => 0,
                    'credit' => $data['amount'],
                ],
            ];
            $entryData = [
                'voucher_type_id' => 1003,
                'voucher_date' => $data['receipt_date'] ?? date('Y-m-d'),
                'module' => 'receipt_voucher',
                // The frontend sends `remarks` (plural); `remark` is kept as a
                // fallback for older clients.
                'remarks' => $data['remarks'] ?? $data['remark'] ?? null,
                'payment_mode' => $data['payment_mode'] ?? null,
                'effects_account' => true,
                'effects_stock' => false,
                'is_effecting' => true,
                'voucher_entries' => $voucherEntries,
                'voucher_reference' => $refVoucherData,
            ];
            // dd($voucherData);
            // dd($entryData);
            $rules = (new VoucherRequest)->rules();
            $validatedEntry = Validator::make($entryData, $rules)->validate();
            //  dd($validatedEntry);
            $receiptVoucher = $this->voucherService->store($validatedEntry);

            // \Log::info('Freight receipt voucher created successfully', ['voucher_id' => $receiptVoucher->id]);
            //  throw new \Exception('No associated freight payment voucher found for the given freight_id.');
            // Logger::info('Freight receipt voucher created successfully', ['voucher_id' => $receiptVoucher->id]);
            return $receiptVoucher;

        } catch (\Exception $e) {
            // Log the exception or handle it as needed
            //  \Log::error('Failed to create freight receipt voucher: ' . $e->getMessage());
            throw new \Exception('Failed to create freight receipt voucher: '.$e->getMessage());
        }

    }

    /**
     * Update an existing freight receipt in place.
     *
     * The receipt number is preserved (passing it stops `generateVoucherNoStep`
     * from consuming a new number), the two ledger entries are updated by id
     * instead of appended, and the existing `freight_payment` reference is kept
     * as-is. The balance guard ignores this receipt's current amount so it can
     * be raised or lowered without being flagged against itself.
     */
    public function updateFreightReceiptVoucher(array $data, int $id): Voucher
    {
        try {
            $receipt = $this->voucherService->getById($id);

            if (! $receipt instanceof Voucher) {
                throw new \Exception('Freight receipt not found with ID: '.$id);
            }

            $refVoucherId = (int) ($data['freight_id'] ?? 0);

            $isLinked = VoucherReference::where('voucher_id', $id)
                ->where('ref_voucher_id', $refVoucherId)
                ->where('type', 'freight_payment')
                ->exists();

            if (! $isLinked) {
                throw new \Exception('Receipt '.$receipt->voucher_no.' does not belong to the selected freight bill.');
            }

            $this->assertFreightBalance($refVoucherId, (float) $data['amount'], $id);

            $existingEntries = $receipt->voucher_entries->sortBy('entry_order')->values();

            // Drop any surplus entries from older data so the updated receipt
            // stays balanced with exactly the debit and credit rows below.
            $surplusIds = $existingEntries->slice(2)->pluck('id');
            if ($surplusIds->isNotEmpty()) {
                VoucherEntry::whereIn('id', $surplusIds)->delete();
            }

            $debitEntry = $existingEntries->get(0);
            $creditEntry = $existingEntries->get(1);

            $voucherEntries = [
                array_filter([
                    'id' => $debitEntry?->id,
                    'voucher_id' => $id,
                    'entry_order' => 1,
                    'account_ledger_id' => $data['transaction_ledger_id'],
                    'debit' => $data['amount'],
                    'credit' => 0,
                ], static fn ($value) => $value !== null),
                array_filter([
                    'id' => $creditEntry?->id,
                    'voucher_id' => $id,
                    'entry_order' => 2,
                    'account_ledger_id' => $data['party_ledger_id'],
                    'debit' => 0,
                    'credit' => $data['amount'],
                ], static fn ($value) => $value !== null),
            ];

            $entryData = [
                // Keep the receipt number stable across edits.
                'voucher_no' => $receipt->voucher_no,
                'voucher_type_id' => 1003,
                'voucher_date' => $data['receipt_date'] ?? $receipt->voucher_date,
                'module' => 'receipt_voucher',
                'remarks' => $data['remarks'] ?? $data['remark'] ?? null,
                'payment_mode' => $data['payment_mode'] ?? null,
                'effects_account' => true,
                'effects_stock' => false,
                'is_effecting' => true,
                'voucher_entries' => $voucherEntries,
            ];

            $rules = (new VoucherRequest)->rules();
            $validatedEntry = Validator::make($entryData, $rules)->validate();

            $updated = $this->voucherService->update($validatedEntry, $id);

            // VoucherRepository::find() is TTL-cached and the update pipeline
            // re-caches the voucher before the entries are rewritten. Without
            // this bump, the edit screen keeps returning the pre-edit amounts
            // (entries and `amount`) until the cache expires.
            VoucherRepositoryFacade::clearCache();

            return $updated;
        } catch (\Exception $e) {
            throw new \Exception('Failed to update freight receipt voucher: '.$e->getMessage());
        }
    }

    /**
     * Refuse a receipt that would settle more than the freight bill owes.
     *
     * The bill's amount comes from its voucher entries; receipts already
     * recorded against it are the vouchers referenced with type
     * `freight_payment` — the same relation used by the receipt list and the
     * computed payment status, so the balance can never disagree with them.
     */
    protected function assertFreightBalance(int $freightVoucherId, float $amount, ?int $excludeVoucherId = null): void
    {
        $bill = $this->voucherService->getById($freightVoucherId);

        if (! $bill instanceof Voucher || $bill->module !== 'freight') {
            throw new \Exception('Freight bill not found with ID: '.$freightVoucherId);
        }

        if ($bill->is_voided) {
            throw new \Exception('Freight bill '.$bill->voucher_no.' has been voided; a receipt cannot be recorded against it.');
        }

        // Face amount = the larger debit/credit total of the balanced voucher
        // (driver-independent: MariaDB returns decimals as strings, SQLite as
        // numbers, so the Voucher::amount accessor can't be relied on here).
        $billTotals = VoucherEntry::where('voucher_id', $freightVoucherId)
            ->selectRaw('COALESCE(SUM(debit), 0) AS debit_total, COALESCE(SUM(credit), 0) AS credit_total')
            ->first();
        $billAmount = round(max((float) ($billTotals->debit_total ?? 0), (float) ($billTotals->credit_total ?? 0)), 2);

        $paymentVoucherIds = VoucherReference::where('ref_voucher_id', $freightVoucherId)
            ->where('type', 'freight_payment')
            ->when($excludeVoucherId, fn ($query) => $query->where('voucher_id', '!=', $excludeVoucherId))
            ->pluck('voucher_id');

        // Every receipt's face value sits on the debit (cash/bank) side.
        $paid = $paymentVoucherIds->isEmpty()
            ? 0.0
            : (float) VoucherEntry::whereIn('voucher_id', $paymentVoucherIds)->sum('debit');

        $balance = round($billAmount - $paid, 2);

        if ($billAmount > 0 && $amount > $balance) {
            throw new \Exception(
                $balance > 0
                    ? 'Receipt amount exceeds the outstanding freight bill balance of '.number_format($balance, 2).'.'
                    : 'Freight bill '.$bill->voucher_no.' is already fully paid.'
            );
        }
    }
}
