<?php

namespace Modules\Voucher\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\StockJournal\Facades\StockJournalFacade;
use Modules\Voucher\Facades\VoucherFacade;
use Modules\Voucher\Models\Voucher;

/**
 * Full-cycle void (cancel) following the standard posted-voucher flow.
 *
 * Nothing is deleted: the original voucher keeps its number, entries and stock
 * journal forever and is only flagged `status = 'void'` (with a mandatory
 * reason, the user and the timestamp). Its financial and inventory effect is
 * cancelled by a linked **reversing document** created on the void date:
 *
 *  - a Reversing Journal (voucher type 1009) whose entries mirror the original
 *    with every debit and credit swapped;
 *  - when the original moved stock, the same reversal voucher carries a new
 *    stock journal that returns the exact quantities to the original godowns,
 *    batches, serial numbers and storage units — at the original valuation
 *    rate, never re-costed.
 *
 * Both documents reference the original through `voucher_references`
 * (`type = 'reversal'`), and the original records `reversal_voucher_id`, so the
 * pair is always traceable. Because reports keep summing the live tables, the
 * original and its reversal net to zero while every historical document —
 * including the voided serial number — stays intact.
 *
 * Before anything is posted, `preview()` lists the accounting lines, stock
 * movements and voucher references the void would affect. Vouchers still
 * referenced by live documents (a sales invoice raised from a delivery note, a
 * receipt against a freight bill) block the void unless the caller explicitly
 * asks to cascade it to them; each cascaded voucher goes through the same
 * guard and gets its own reversing journal.
 */
class VoucherVoidService
{
    /** Seeded voucher type id for Reversing Journal. */
    private const REVERSING_JOURNAL_TYPE_ID = 1009;

    // ──────────────────────────────────────────────
    //  Preview
    // ──────────────────────────────────────────────

    /**
     * Everything the void would affect, for the confirmation dialog.
     */
    public function preview(int $voucherId): array
    {
        $voucher = Voucher::findOrFail($voucherId);

        $voucherType = DB::table('voucher_types')
            ->where('id', $voucher->voucher_type_id)
            ->value('name');

        $accounting = DB::table('voucher_entries as ve')
            ->leftJoin('account_ledgers as al', 'al.id', '=', 've.account_ledger_id')
            ->where('ve.voucher_id', $voucherId)
            ->orderBy('ve.entry_order')
            ->select([
                'al.id as ledger_id',
                'al.name as ledger',
                'al.code as ledger_code',
                'al.ledgerable_type',
                'al.ledgerable_id',
                'al.account_group_id',
                've.debit',
                've.credit',
            ])
            ->get();

        $children = collect($this->referenceRows($voucherId, 'child'));
        $parents = collect($this->referenceRows($voucherId, 'parent'));

        // Only live children block a void — a reference to a voucher that has
        // already been voided no longer carries any effect.
        $blockers = $children
            ->reject(fn (array $row) => $row['isVoided'])
            ->values();

        return [
            'voucher' => [
                'id' => $voucher->id,
                'voucherNo' => $voucher->voucher_no,
                'voucherDate' => $voucher->voucher_date?->format('Y-m-d'),
                'voucherType' => $voucherType,
                'voucherTypeId' => $voucher->voucher_type_id,
                'module' => $voucher->module,
                'amount' => $this->liveAmount($voucher),
                'status' => $voucher->status,
                'isVoided' => $voucher->is_voided,
                'remarks' => $voucher->remarks,
            ],
            'accounting' => [
                'entries' => $accounting->map(fn ($entry) => [
                    'ledgerId' => $entry->ledger_id !== null ? (int) $entry->ledger_id : null,
                    'ledger' => $entry->ledger,
                    'ledgerCode' => $entry->ledger_code,
                    'ledgerableType' => $entry->ledgerable_type,
                    'ledgerableId' => $entry->ledgerable_id,
                    'accountGroupId' => $entry->account_group_id,
                    'debit' => (float) $entry->debit,
                    'credit' => (float) $entry->credit,
                ])->values(),
                'totalDebit' => (float) $accounting->sum('debit'),
                'totalCredit' => (float) $accounting->sum('credit'),
            ],
            'stock' => $this->stockEffect($voucher),
            'relatedVouchers' => $children,
            'references' => $parents,
            'deliveryLock' => $this->deliveryLock($voucherId),
            'reversalVoucher' => $this->reversalVoucher($voucher),
            'blockers' => $blockers,
            'canVoid' => ! $voucher->is_voided && $blockers->isEmpty(),
            'alreadyVoided' => $voucher->is_voided,
        ];
    }

    // ──────────────────────────────────────────────
    //  Void
    // ──────────────────────────────────────────────

    /**
     * Void a voucher by posting its reversing document.
     *
     * `reason` is mandatory (audit requirement). With `cascade` set, the live
     * vouchers referencing this one are voided first — each through the same
     * guard, each with its own reversing journal.
     */
    public function void(int $voucherId, array $data = []): Voucher
    {
        $reason = trim((string) ($data['reason'] ?? ''));

        if ($reason === '') {
            throw ValidationException::withMessages([
                'reason' => 'A void reason is required to void a posted voucher.',
            ]);
        }

        return DB::transaction(function () use ($voucherId, $data, $reason) {
            $voucher = Voucher::lockForUpdate()->findOrFail($voucherId);

            if ($voucher->is_voided) {
                throw ValidationException::withMessages([
                    'voucher' => "Voucher {$voucher->voucher_no} is already voided.",
                ]);
            }

            $preview = $this->preview($voucherId);
            $cascade = (bool) ($data['cascade'] ?? false);

            if (count($preview['blockers']) > 0 && ! $cascade) {
                $list = collect($preview['blockers'])
                    ->map(fn (array $row) => "{$row['voucherNo']} ({$row['voucherType']})")
                    ->implode(', ');

                throw ValidationException::withMessages([
                    'voucher' => "This voucher is referenced by {$list}. Void those vouchers first, "
                        .'or void this voucher together with them.',
                ]);
            }

            if ($cascade) {
                foreach ($preview['blockers'] as $blocker) {
                    $this->void($blocker['id'], [
                        'cascade' => true,
                        'reason' => $reason,
                    ]);
                }
            }

            // The original voucher is never touched beyond its void flag: the
            // reversal carries the cancellation, so the number, entries and
            // stock journal remain intact for the audit trail.
            $reversal = $this->postReversal($voucher, $reason);

            $voucher->forceFill([
                'status' => 'void',
                'voided_at' => now(),
                'voided_by' => auth()->id(),
                'void_reason' => $reason,
                'reversal_voucher_id' => $reversal->id,
                'void_snapshot' => [
                    'amount' => $preview['voucher']['amount'],
                    'voucherNo' => $preview['voucher']['voucherNo'],
                    'voucherDate' => $preview['voucher']['voucherDate'],
                    'voucherType' => $preview['voucher']['voucherType'],
                    'accounting' => $preview['accounting'],
                    'stock' => $preview['stock'],
                    'relatedVouchers' => $preview['relatedVouchers'],
                    'reversalVoucherId' => $reversal->id,
                    'reversalVoucherNo' => $reversal->voucher_no,
                    'reversalVoucherDate' => $reversal->voucher_date?->format('Y-m-d'),
                    'reason' => $reason,
                    'partyLedger' => $this->ledgerSummary($preview['accounting']['entries'], 'party'),
                    'transactionLedger' => $this->ledgerSummary($preview['accounting']['entries'], 'transaction'),
                ],
            ])->save();

            $this->releaseDeliveryLock($voucherId);

            return $voucher->fresh(['voucher_type', 'voucher_entries', 'voucher_dispatch_detail']);
        });
    }

    /**
     * Create the linked reversal: Reversing Journal (1009) with mirrored ledger
     * entries plus, when the original moved stock, a stock journal that returns
     * the goods at their original valuation.
     */
    protected function postReversal(Voucher $original, string $reason): Voucher
    {
        $voidDate = now()->toDateString();
        $voucherTypeName = DB::table('voucher_types')
            ->where('id', $original->voucher_type_id)
            ->value('name') ?? 'Voucher';

        $stockJournalId = $this->cloneStockJournal($original, $reason, $voidDate);

        $entries = DB::table('voucher_entries')
            ->where('voucher_id', $original->id)
            ->orderBy('entry_order')
            ->get()
            ->map(fn ($entry) => [
                'entry_order' => $entry->entry_order,
                'account_ledger_id' => $entry->account_ledger_id,
                // Swap the sides — this is the reversing entry.
                'debit' => (float) $entry->credit,
                'credit' => (float) $entry->debit,
                'remarks' => "Reversal of {$voucherTypeName} {$original->voucher_no}",
            ])
            ->all();

        $payload = [
            'voucher_date' => $voidDate,
            'voucher_type_id' => self::REVERSING_JOURNAL_TYPE_ID,
            'company_id' => $original->company_id,
            'module' => 'reversal',
            'reference_no' => $original->voucher_no,
            'reference_date' => $original->voucher_date?->toDateString(),
            'remarks' => mb_substr(
                "Reversal of {$voucherTypeName} {$original->voucher_no} voided on {$voidDate}. Reason: {$reason}",
                0,
                255
            ),
            'voucher_entries' => $entries,
            'voucher_reference' => [
                'ref_voucher_id' => $original->id,
                'type' => 'reversal',
            ],
            'effects_account' => true,
            'effects_stock' => $stockJournalId !== null,
        ];

        if ($stockJournalId !== null) {
            $payload['stock_journal_id'] = $stockJournalId;
        }

        // store() generates the reversal's own voucher number, so the voided
        // number is never re-used and the sequence stays intact.
        $reversal = VoucherFacade::store($payload);

        if ($stockJournalId !== null) {
            DB::table('stock_journals')
                ->where('id', $stockJournalId)
                ->update(['voucher_id' => $reversal->id]);
        }

        return $reversal;
    }

    /**
     * Mirror the original stock journal: same items, quantities, units, rates,
     * godowns, batches, serial numbers and storage splits, with every movement
     * flipped (out → in). Valuation is copied verbatim so the inventory value
     * returns exactly to where it left.
     */
    protected function cloneStockJournal(Voucher $original, string $reason, string $voidDate): ?int
    {
        if (! $original->stock_journal_id) {
            return null;
        }

        $entryRows = DB::table('stock_journal_entries')
            ->where('stock_journal_id', $original->stock_journal_id)
            ->orderBy('entry_order')
            ->get();

        if ($entryRows->isEmpty()) {
            return null;
        }

        $originalJournal = DB::table('stock_journals')
            ->where('id', $original->stock_journal_id)
            ->first(['type']);

        // Journal + journal_no through the normal service (numbering stays in
        // one place); the entry tree is cloned below so no request validation
        // drops historical unit / batch / serial data.
        $journal = StockJournalFacade::store([
            'journal_date' => $voidDate,
            'type' => $this->flipMovement($originalJournal?->type ?? 'in'),
            'remarks' => mb_substr("Reversal of {$original->voucher_no}: {$reason}", 0, 255),
        ]);

        $entryIds = $entryRows->pluck('id')->all();

        $godownRowsByEntry = DB::table('stock_journal_godown_entries')
            ->whereIn('stock_journal_entry_id', $entryIds)
            ->orderBy('entry_order')
            ->get()
            ->groupBy('stock_journal_entry_id');

        $storageRowsByEntry = DB::table('stock_journal_storage_unit_entries')
            ->whereIn('stock_journal_entry_id', $entryIds)
            ->orderBy('entry_order')
            ->get()
            ->groupBy('stock_journal_entry_id');

        $batchRowsByGodown = DB::table('stock_journal_batch_entries')
            ->whereIn('stock_journal_godown_entry_id', $godownRowsByEntry->flatten(1)->pluck('id')->all())
            ->get()
            ->groupBy('stock_journal_godown_entry_id');

        // Batches may also hang directly off the entry, without a godown split.
        $batchRowsByEntry = DB::table('stock_journal_batch_entries')
            ->whereIn('stock_journal_entry_id', $entryIds)
            ->whereNull('stock_journal_godown_entry_id')
            ->get()
            ->groupBy('stock_journal_entry_id');

        foreach ($entryRows as $entry) {
            $newEntryId = DB::table('stock_journal_entries')->insertGetId([
                'stock_journal_id' => $journal->id,
                'entry_order' => $entry->entry_order,
                'stock_item_id' => $entry->stock_item_id,
                'stock_unit_id' => $entry->stock_unit_id,
                'alternate_unit_id' => $entry->alternate_unit_id,
                'unit_ratio' => $entry->unit_ratio,
                'item_cost' => $entry->item_cost,
                'actual_quantity' => $entry->actual_quantity,
                'billing_quantity' => $entry->billing_quantity,
                'rate' => $entry->rate,
                'rate_unit_id' => $entry->rate_unit_id,
                'rate_unit_ratio' => $entry->rate_unit_ratio ?? 1,
                'discount_percentage' => $entry->discount_percentage,
                'discount' => $entry->discount,
                'amount' => $entry->amount,
                'movement_type' => $this->flipMovement($entry->movement_type),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            foreach ($batchRowsByEntry->get($entry->id, []) as $batch) {
                $this->insertBatchEntry($batch, $newEntryId, null);
            }

            foreach ($godownRowsByEntry->get($entry->id, []) as $godown) {
                $newGodownId = DB::table('stock_journal_godown_entries')->insertGetId([
                    'stock_journal_entry_id' => $newEntryId,
                    'entry_order' => $godown->entry_order,
                    'godown_id' => $godown->godown_id,
                    'batch_no' => $godown->batch_no,
                    'mfg_date' => $godown->mfg_date,
                    'expiry_date' => $godown->expiry_date,
                    'serial_no' => $godown->serial_no,
                    'actual_quantity' => $godown->actual_quantity,
                    'billing_quantity' => $godown->billing_quantity,
                    'rate' => $godown->rate,
                    'discount_percentage' => $godown->discount_percentage,
                    'discount' => $godown->discount,
                    'amount' => $godown->amount,
                    'movement_type' => $this->flipMovement($godown->movement_type),
                    'remarks' => $godown->remarks,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                foreach ($batchRowsByGodown->get($godown->id, []) as $batch) {
                    $this->insertBatchEntry($batch, $newEntryId, $newGodownId);
                }
            }

            foreach ($storageRowsByEntry->get($entry->id, []) as $storage) {
                DB::table('stock_journal_storage_unit_entries')->insert([
                    'stock_journal_entry_id' => $newEntryId,
                    'entry_order' => $storage->entry_order,
                    'storage_unit_id' => $storage->storage_unit_id,
                    'batch_no' => $storage->batch_no,
                    'mfg_date' => $storage->mfg_date,
                    'expiry_date' => $storage->expiry_date,
                    'serial_no' => $storage->serial_no,
                    'actual_quantity' => $storage->actual_quantity,
                    'billing_quantity' => $storage->billing_quantity,
                    'rate' => $storage->rate,
                    'discount_percentage' => $storage->discount_percentage,
                    'discount' => $storage->discount,
                    'amount' => $storage->amount,
                    'movement_type' => $this->flipMovement($storage->movement_type),
                    'remarks' => $storage->remarks,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }

        return $journal->id;
    }

    /**
     * Copy one batch/serial row onto the reversal journal. `amount` is a
     * generated column (quantity × rate), so it is never written.
     */
    protected function insertBatchEntry(object $batch, int $entryId, ?int $godownEntryId): void
    {
        DB::table('stock_journal_batch_entries')->insert([
            'stock_journal_entry_id' => $entryId,
            'stock_journal_godown_entry_id' => $godownEntryId,
            'movement_type' => $this->flipMovement($batch->movement_type),
            'batch_no' => $batch->batch_no,
            'mfg_date' => $batch->mfg_date,
            'expiry_date' => $batch->expiry_date,
            'serial_no' => $batch->serial_no,
            'quantity' => $batch->quantity,
            'rate' => $batch->rate,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** out → in, in → out; other journal/movement types stay as they are. */
    protected function flipMovement(?string $movement): string
    {
        return match ($movement) {
            'in' => 'out',
            'out' => 'in',
            default => (string) $movement,
        };
    }

    /**
     * An open delivery lock would otherwise keep flagging the voided voucher as
     * postponed in the day book; closing the row preserves the history.
     */
    protected function releaseDeliveryLock(int $voucherId): void
    {
        DB::table('delivery_locks')
            ->where('voucher_id', $voucherId)
            ->where('is_locked', true)
            ->whereNull('unlocked_at')
            ->update([
                'is_locked' => false,
                'unlocked_at' => now(),
                'updated_at' => now(),
            ]);
    }

    // ──────────────────────────────────────────────
    //  Snapshot helpers
    // ──────────────────────────────────────────────

    /**
     * Party / transaction ledger as it was at void time — same detection rules
     * VoucherService::attachListInfo() uses on live entries.
     *
     * @param  Collection<int, array<string, mixed>>  $entries
     */
    protected function ledgerSummary($entries, string $kind): ?array
    {
        $partyTypes = ['customer', 'supplier', 'distributor', 'transporter'];
        $transactionGroups = [40001, 50001, 10009];

        $row = collect($entries)->first(function (array $entry) use ($kind, $partyTypes, $transactionGroups) {
            return $kind === 'party'
                ? in_array($entry['ledgerableType'] ?? null, $partyTypes, true)
                : in_array((int) ($entry['accountGroupId'] ?? 0), $transactionGroups, true);
        });

        if (! $row || ! $row['ledgerId']) {
            return null;
        }

        return [
            'id' => $row['ledgerId'],
            'name' => $row['ledger'],
            'code' => $row['ledgerCode'],
            'ledgerable_type' => $row['ledgerableType'],
            'ledgerable_id' => $row['ledgerableId'],
            'account_group_id' => $row['accountGroupId'],
            'current_balance' => 0,
        ];
    }

    /** @return Collection<int, int> */
    protected function stockEntryIds(Voucher $voucher)
    {
        if (! $voucher->stock_journal_id) {
            return collect();
        }

        return DB::table('stock_journal_entries')
            ->where('stock_journal_id', $voucher->stock_journal_id)
            ->pluck('id');
    }

    /** Stock movements and godown split the voucher currently carries. */
    protected function stockEffect(Voucher $voucher): ?array
    {
        $entryIds = $this->stockEntryIds($voucher);
        if ($entryIds->isEmpty()) {
            return null;
        }

        $journal = DB::table('stock_journals')
            ->where('id', $voucher->stock_journal_id)
            ->first(['journal_no', 'journal_date', 'type']);

        $entries = DB::table('stock_journal_entries as sje')
            ->leftJoin('stock_items as si', 'si.id', '=', 'sje.stock_item_id')
            ->leftJoin('stock_units as su', 'su.id', '=', 'sje.stock_unit_id')
            ->whereIn('sje.id', $entryIds)
            ->orderBy('sje.entry_order')
            ->select([
                'sje.id',
                'si.name as item',
                'sje.actual_quantity',
                'sje.billing_quantity',
                'su.name as unit',
                'sje.movement_type',
                'sje.amount',
                'si.is_maintain_batch as maintains_batch',
            ])
            ->get();

        $godownsByEntry = DB::table('stock_journal_godown_entries as sge')
            ->leftJoin('godowns as g', 'g.id', '=', 'sge.godown_id')
            ->whereIn('sge.stock_journal_entry_id', $entryIds)
            ->select([
                'sge.stock_journal_entry_id',
                'g.name as godown',
                'sge.batch_no',
                'sge.serial_no',
                'sge.actual_quantity',
            ])
            ->get()
            ->groupBy('stock_journal_entry_id');

        return [
            'journalNo' => $journal->journal_no ?? null,
            'journalDate' => $journal->journal_date ? substr((string) $journal->journal_date, 0, 10) : null,
            'type' => $journal->type ?? null,
            'entries' => $entries->map(fn ($entry) => [
                'item' => $entry->item,
                'quantity' => (float) $entry->actual_quantity,
                'billingQuantity' => (float) $entry->billing_quantity,
                'unit' => $entry->unit,
                'movementType' => $entry->movement_type,
                'amount' => (float) $entry->amount,
                'isMaintainBatch' => (bool) $entry->maintains_batch,
                'godowns' => collect($godownsByEntry->get($entry->id, []))
                    ->map(fn ($godown) => [
                        'godown' => $godown->godown,
                        // Non-batch items never show a batch in the void preview.
                        'batchNo' => $entry->maintains_batch ? $godown->batch_no : null,
                        'serialNo' => $godown->serial_no,
                        'quantity' => (float) $godown->actual_quantity,
                    ])->values(),
            ])->values(),
        ];
    }

    /** The reversing document already posted for a voided voucher, if any. */
    protected function reversalVoucher(Voucher $voucher): ?array
    {
        $reversalId = $voucher->reversal_voucher_id
            ?? ($voucher->void_snapshot['reversalVoucherId'] ?? null);

        if (! $reversalId) {
            return null;
        }

        $row = DB::table('vouchers as v')
            ->leftJoin('voucher_types as vt', 'vt.id', '=', 'v.voucher_type_id')
            ->where('v.id', $reversalId)
            ->first(['v.id', 'v.voucher_no', 'v.voucher_date', 'vt.name as voucher_type']);

        if (! $row) {
            return null;
        }

        return [
            'id' => (int) $row->id,
            'voucherNo' => $row->voucher_no,
            'voucherDate' => $row->voucher_date ? substr((string) $row->voucher_date, 0, 10) : null,
            'voucherType' => $row->voucher_type,
        ];
    }

    // ──────────────────────────────────────────────
    //  Reference helpers
    // ──────────────────────────────────────────────

    /**
     * Voucher references in either direction.
     *
     * child  — vouchers whose `ref_voucher_id` points at this voucher
     *          (e.g. the freight bill / sales invoice raised against a note);
     * parent — vouchers this voucher references.
     */
    protected function referenceRows(int $voucherId, string $direction): array
    {
        $isChild = $direction === 'child';

        $rows = DB::table('voucher_references as vr')
            ->join('vouchers as v', 'v.id', '=', $isChild ? 'vr.voucher_id' : 'vr.ref_voucher_id')
            ->leftJoin('voucher_types as vt', 'vt.id', '=', 'v.voucher_type_id')
            ->where($isChild ? 'vr.ref_voucher_id' : 'vr.voucher_id', $voucherId)
            ->orderBy('v.id')
            ->select([
                'v.id',
                'v.voucher_no',
                'v.voucher_date',
                'v.voucher_type_id',
                'v.module',
                'v.status',
                'vt.name as voucher_type',
                'vr.type as reference_type',
            ])
            ->get();

        return $rows->map(fn ($row) => [
            'id' => (int) $row->id,
            'voucherNo' => $row->voucher_no,
            'voucherDate' => $row->voucher_date ? substr((string) $row->voucher_date, 0, 10) : null,
            'voucherType' => $row->voucher_type,
            'voucherTypeId' => (int) $row->voucher_type_id,
            'module' => $row->module,
            'referenceType' => $row->reference_type,
            'isVoided' => $row->status === 'void',
        ])->all();
    }

    protected function deliveryLock(int $voucherId): ?array
    {
        $lock = DB::table('delivery_locks')
            ->where('voucher_id', $voucherId)
            ->where('is_locked', true)
            ->whereNull('unlocked_at')
            ->orderByDesc('id')
            ->first(['reason', 'note', 'locked_at']);

        if (! $lock) {
            return null;
        }

        return [
            'reason' => $lock->reason,
            'note' => $lock->note,
            'lockedAt' => $lock->locked_at,
        ];
    }

    /** Total debit (falling back to credit) currently carried by the voucher. */
    protected function liveAmount(Voucher $voucher): float
    {
        $totals = DB::table('voucher_entries')
            ->where('voucher_id', $voucher->id)
            ->selectRaw('COALESCE(SUM(debit), 0) as debit, COALESCE(SUM(credit), 0) as credit')
            ->first();

        $debit = (float) ($totals->debit ?? 0);
        $credit = (float) ($totals->credit ?? 0);

        return $debit > 0 ? $debit : $credit;
    }
}
