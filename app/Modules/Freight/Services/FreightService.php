<?php

namespace Modules\Freight\Services;

use App\Support\Services\BaseService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Modules\AccountLedger\Contracts\AccountLedgerServiceInterface;
use Modules\AccountLedger\Models\AccountLedger;
use Modules\Freight\Contracts\FreightServiceInterface;
use Modules\Godown\Contracts\GodownServiceInterface;
use Modules\Godown\Models\Godown;
use Modules\Voucher\Contracts\VoucherServiceInterface;
use Modules\Voucher\Models\Voucher;
use Modules\Voucher\Requests\VoucherRequest;
use Modules\Voucher\Services\DeliveryLockService;
use Modules\VoucherDispatchDetail\Contracts\VoucherDispatchDetailServiceInterface;
use Modules\VoucherDispatchDetail\Models\VoucherDispatchDetail;
use Modules\VoucherDispatchDetail\Requests\VoucherDispatchDetailRequest;
use Modules\VoucherReference\Contracts\VoucherReferenceServiceInterface;

class FreightService extends BaseService implements FreightServiceInterface
{
    // Freight bills are vouchers (module = freight); there is no `freights` table.
    protected string $modelClass = Voucher::class;

    protected $deliverNoteVoucherTypeID = 2001; // delivery note

    protected $salesVoucherTypeID = 1006; // sales voucher

    protected $receiptVoucherTypeID = 1003;

    protected $salesAccountLedgerID = 3000001; // sales account ledger id

    public function __construct(
        protected AccountLedgerServiceInterface $accountLedgerService,
        protected VoucherServiceInterface $voucherService,
        protected VoucherReferenceServiceInterface $voucherReferenceService,
        protected VoucherDispatchDetailServiceInterface $voucherDispatchDetailService,
        protected GodownServiceInterface $godownService,
        protected DeliveryLockService $deliveryLockService
    ) {
        $this->defaultResource = [
            'voucher_type',
            'voucher_dispatch_detail.weightUnit',
            'voucher_party',
            'voucher_entries.account_ledger',
            'voucher_references.reference_voucher.voucher_dispatch_detail',
            'company',
            'fiscal_year',
        ];
    }

    /**
     * Lock (postpone) a delivery note with a preset reason and optional note.
     * Allowed before and after the freight bill is prepared; the lock is an
     * indicator only and does not block any downstream action.
     */
    public function lockDelivery(int $id, array $data): Voucher
    {
        Voucher::findOrFail($id);

        $this->deliveryLockService->lockOrUnlock($id, true, $data);

        return Voucher::with(array_merge($this->defaultResource, [
            'delivery_lock',
            'delivery_lock.creator',
            'latest_lock',
            'latest_lock.creator',
            'latest_lock.updater',
        ]))->findOrFail($id);
    }

    /** Unlock a previously postponed delivery. */
    public function unlockDelivery(int $id): Voucher
    {
        Voucher::findOrFail($id);

        $this->deliveryLockService->lockOrUnlock($id, false, []);

        return Voucher::with(array_merge($this->defaultResource, [
            'delivery_lock',
            'delivery_lock.creator',
            'latest_lock',
            'latest_lock.creator',
            'latest_lock.updater',
        ]))->findOrFail($id);
    }

    public function getAll(): Collection
    {
        return $this->voucherService->getByModule('freight');
    }

    public function getDeliveryNote(int $page = 1, int $perPage = 10, array $filters = []): LengthAwarePaginator
    {
        [$fiscalYearId, $startDate, $endDate] = $this->getUserFiscalYearPeriod();

        // Stock journal hierarchy is eager-loaded so the frontend can auto-fill
        // the freight dispatch-details Weight from the delivery note's entries
        // (same shape as getDeliveryNotesWithStockJournalsQuery()).
        $query = Voucher::with(array_merge($this->defaultResource, [
            'delivery_lock.creator',
            'latest_lock.creator',
            'latest_lock.updater',
            'stock_journal.stock_journal_entries.stock_item',
            'stock_journal.stock_journal_entries.stock_unit',
            'stock_journal.stock_journal_entries.stock_journal_godown_entries.godown',
        ]))
            ->where('vouchers.voucher_type_id', $this->deliverNoteVoucherTypeID)
            ->notVoided()
            ->whereNotNull('vouchers.stock_journal_id')
            // Fiscal year period scope (uses user's custom reporting period from user_fiscal_years)
            ->where('vouchers.fiscal_year_id', $fiscalYearId)
            ->whereBetween('vouchers.voucher_date', [$startDate, $endDate]);

        // Shared list filters (freight_status, zone, dates, search, fare range)
        $this->applyDeliveryNoteFilters($query, $filters);

        $query->select('vouchers.*');
        $this->applyDeliveryNoteSorting($query);

        $vouchers = $query->paginate($perPage);

        // Attach computed ledger info (party/transaction ledger, amount,
        // payment status) in bulk — a handful of grouped queries for the whole
        // page instead of the per-voucher attachLedgerInfo() N+1 (4 ledger SUM
        // queries + payment-status lookups per voucher).
        $vouchers->setCollection(
            $this->voucherService->attachListInfo($vouchers->getCollection())
        );

        // The grid offers the payment receipt for the freight bill generated
        // from each delivery note — expose that bill and its settled amount.
        $this->attachFreightBillInfo($vouchers->getCollection());

        return $vouchers;
    }

    /**
     * Attach the freight bill (freight voucher) generated for each delivery
     * note, plus the amount already received against it.
     *
     * A freight bill is the voucher with `module = freight` that references the
     * delivery note with type `freight`; receipts settle it through references
     * of type `freight_payment`. Both relation directions are resolved here in
     * a handful of grouped queries so the Freight grid can show the receipt
     * action and its balance without a request per row.
     */
    private function attachFreightBillInfo(Collection $deliveryNotes): void
    {
        if ($deliveryNotes->isEmpty()) {
            return;
        }

        $deliveryNoteIds = $deliveryNotes->pluck('id')->all();

        $freightBills = DB::table('voucher_references')
            ->join('vouchers as bill', 'bill.id', '=', 'voucher_references.voucher_id')
            ->whereIn('voucher_references.ref_voucher_id', $deliveryNoteIds)
            ->where('voucher_references.type', 'freight')
            ->where('bill.module', 'freight')
            ->select(
                'voucher_references.ref_voucher_id',
                'bill.id as freight_voucher_id',
                'bill.voucher_no',
            )
            ->get()
            ->keyBy('ref_voucher_id');

        if ($freightBills->isEmpty()) {
            return;
        }

        $freightVoucherIds = $freightBills->pluck('freight_voucher_id')->all();

        // Face amount = the larger of the voucher's debit/credit totals (a
        // balanced voucher has equal totals). Computed from both sides instead
        // of Voucher::amount because decimal columns come back as strings on
        // MariaDB and numbers on SQLite.
        $billTotals = [];
        foreach (DB::table('voucher_entries')->whereIn('voucher_id', $freightVoucherIds)
            ->get(['voucher_id', 'debit', 'credit']) as $entry) {
            $totals = $billTotals[$entry->voucher_id] ?? ['debit' => 0.0, 'credit' => 0.0];
            $totals['debit'] += (float) $entry->debit;
            $totals['credit'] += (float) $entry->credit;
            $billTotals[$entry->voucher_id] = $totals;
        }

        // Receipts linked to each freight bill and the amount they settle.
        $paymentRefs = DB::table('voucher_references')
            ->whereIn('ref_voucher_id', $freightVoucherIds)
            ->where('type', 'freight_payment')
            ->get(['ref_voucher_id', 'voucher_id']);

        $paidTotals = [];
        $paymentVoucherIds = $paymentRefs->pluck('voucher_id')->unique()->values()->all();
        if ($paymentVoucherIds !== []) {
            foreach (DB::table('voucher_entries')->whereIn('voucher_id', $paymentVoucherIds)
                ->get(['voucher_id', 'debit', 'credit']) as $entry) {
                $totals = $paidTotals[$entry->voucher_id] ?? ['debit' => 0.0, 'credit' => 0.0];
                $totals['debit'] += (float) $entry->debit;
                $totals['credit'] += (float) $entry->credit;
                $paidTotals[$entry->voucher_id] = $totals;
            }
        }

        $paidByFreight = [];
        foreach ($paymentRefs as $ref) {
            $totals = $paidTotals[$ref->voucher_id] ?? ['debit' => 0.0, 'credit' => 0.0];
            $paidByFreight[$ref->ref_voucher_id] = ($paidByFreight[$ref->ref_voucher_id] ?? 0)
                + max($totals['debit'], $totals['credit']);
        }

        foreach ($deliveryNotes as $note) {
            $bill = $freightBills->get($note->id);
            if (! $bill) {
                continue;
            }

            $totals = $billTotals[$bill->freight_voucher_id] ?? ['debit' => 0.0, 'credit' => 0.0];
            $amount = round(max($totals['debit'], $totals['credit']), 2);
            $paid = round((float) ($paidByFreight[$bill->freight_voucher_id] ?? 0), 2);

            // Synthetic attributes: serialized as camelCase by VoucherResource
            // and never persisted (the list models are not saved).
            $note->setAttribute('freight_voucher_id', (int) $bill->freight_voucher_id);
            $note->setAttribute('freight_voucher_no', $bill->voucher_no);
            $note->setAttribute('freight_bill_amount', $amount);
            $note->setAttribute('freight_paid_amount', $paid);
            $note->setAttribute('freight_payment_status', match (true) {
                $amount > 0 && $paid >= $amount => 'paid',
                $paid > 0 => 'partially_paid',
                default => 'unpaid',
            });
        }
    }

    /**
     * Column sorting for the delivery-note grid.
     *
     * `sort_by` is the grid's column id (camelCase) or a snake_case key and
     * `sort_order` is asc/desc. Before this existed the list was hard-wired to
     * newest-first, so clicking the Date header did nothing.
     */
    private function applyDeliveryNoteSorting(Builder $query): void
    {
        $sortBy = Str::snake((string) request()->input('sort_by', ''));
        $direction = strtolower((string) request()->input('sort_order')) === 'asc' ? 'asc' : 'desc';

        match ($sortBy) {
            'voucher_date', 'date' => $query->orderBy('vouchers.voucher_date', $direction)
                ->orderBy('vouchers.voucher_no', $direction),
            'voucher_no', 'voucher_number', 'delivery_no' => $query->orderBy('vouchers.voucher_no', $direction),
            'party', 'party_name', 'distributor' => $query->leftJoin('voucher_parties AS vp_sort', 'vp_sort.voucher_id', '=', 'vouchers.id')
                ->reorder()
                ->orderBy('vp_sort.name', $direction)
                ->select('vouchers.*'),
            // Default list order: newest delivery notes first.
            default => $query->orderBy('vouchers.voucher_date', 'desc')
                ->orderBy('vouchers.voucher_no', 'desc'),
        };
    }

    public function getDeliveryNoteOverallTotalFare(array $filters = [], bool $withFreightStatus = true): float
    {
        [$fiscalYearId, $startDate, $endDate] = $this->getUserFiscalYearPeriod();

        $query = Voucher::where('vouchers.voucher_type_id', $this->deliverNoteVoucherTypeID)
            ->notVoided()
            ->whereNotNull('vouchers.stock_journal_id')
            ->where('vouchers.fiscal_year_id', $fiscalYearId)
            ->whereBetween('vouchers.voucher_date', [$startDate, $endDate]);

        // Shared list filters (freight_status, zone, dates, search, fare range)
        $this->applyDeliveryNoteFilters($query, $filters, withFreightStatus: $withFreightStatus);

        return (float) $query
            ->join('voucher_dispatch_details', 'vouchers.id', '=', 'voucher_dispatch_details.voucher_id')
            ->sum('voucher_dispatch_details.total_fare');
    }

    /**
     * Count of currently postponed (locked) delivery notes for the Freight
     * screen header.
     *
     * Deliberately ignores the freight_status toggle so the postponed counter
     * stays stable while the user flips between Pending/Prepared/Postponed —
     * zone, date, search and fare filters still apply.
     */
    public function getDeliveryNotePostponedCount(array $filters = []): int
    {
        [$fiscalYearId, $startDate, $endDate] = $this->getUserFiscalYearPeriod();

        $query = Voucher::where('vouchers.voucher_type_id', $this->deliverNoteVoucherTypeID)
            ->notVoided()
            ->whereNotNull('vouchers.stock_journal_id')
            ->where('vouchers.fiscal_year_id', $fiscalYearId)
            ->whereBetween('vouchers.voucher_date', [$startDate, $endDate])
            ->whereHas('delivery_lock');

        $this->applyDeliveryNoteFilters($query, $filters, withFreightStatus: false);

        return (int) $query->count('vouchers.id');
    }

    /**
     * Filters shared by the delivery-note list, its fare aggregate and the
     * postponed counter, so a filter can never mean one thing in the grid and
     * another in its totals.
     *
     * @param  Builder  $query  vouchers query (delivery-note scoped by caller)
     */
    private function applyDeliveryNoteFilters($query, array $filters, bool $withFreightStatus = true): void
    {
        // freight_status: pending = fare not entered yet, prepared = fare entered,
        // locked = postponed (delivery locked), all = both fare states.
        if ($withFreightStatus) {
            $this->applyFreightStatusFilter($query, $filters);
        }

        // Zone filter (zone itself + its child godowns)
        $this->applyZoneFilter($query, $filters);

        // Report scope: include active and released lock rows, but exclude
        // deliveries that have never had a lock. A dedicated filter prevents
        // the client from downloading the entire delivery-note period.
        if (! empty($filters['lock_history'])) {
            $query->whereHas('deliveryLocks');
        }

        // Date range filter
        if (! empty($filters['date_from'])) {
            $query->where('vouchers.voucher_date', '>=', $filters['date_from']);
        }
        if (! empty($filters['date_to'])) {
            $query->where('vouchers.voucher_date', '<=', $filters['date_to']);
        }

        // Search filter - searches across multiple fields
        $this->applySearchFilter($query, $filters);

        // Fare amount range filter (dispatch-detail total_fare)
        $this->applyAmountRangeFilter($query, $filters);
    }

    /**
     * Text search across the delivery-note list — one definition shared by
     * getDeliveryNote() and getDeliveryNoteOverallTotalFare() so the list and
     * its fare aggregate can never disagree about what matches.
     *
     * Matches (LIKE %term%):
     * - voucher_no, remarks
     * - dispatch details: carrier (transporter), motor vehicle no, source,
     *   destination (incl. secondary), LR/bill-of-lading no, dispatched
     *   through, order no, receipt doc no
     * - party name (voucher_party)
     * - stock item names carried on the delivery note's stock entries
     */
    private function applySearchFilter($query, array $filters): void
    {
        if (empty($filters['search'])) {
            return;
        }

        $search = $filters['search'];
        $query->where(function ($q) use ($search) {
            $q->where('vouchers.voucher_no', 'like', "%{$search}%")
                ->orWhere('vouchers.remarks', 'like', "%{$search}%")
                ->orWhereHas('voucher_dispatch_detail', function ($sq) use ($search) {
                    $sq->where('carrier_name', 'like', "%{$search}%")
                        ->orWhere('motor_vehicle_no', 'like', "%{$search}%")
                        ->orWhere('source', 'like', "%{$search}%")
                        ->orWhere('destination', 'like', "%{$search}%")
                        ->orWhere('destination_secondary', 'like', "%{$search}%")
                        ->orWhere('bill_of_lading_no', 'like', "%{$search}%")
                        ->orWhere('dispatched_through', 'like', "%{$search}%")
                        ->orWhere('order_number', 'like', "%{$search}%")
                        ->orWhere('receipt_doc_no', 'like', "%{$search}%");
                })
                ->orWhereHas('voucher_party', function ($sq) use ($search) {
                    $sq->where('name', 'like', "%{$search}%");
                })
                ->orWhereHas('stock_journal.stock_journal_entries.stock_item', function ($sq) use ($search) {
                    $sq->where('stock_items.name', 'like', "%{$search}%")
                        ->orWhere('stock_items.code', 'like', "%{$search}%");
                });
        });
    }

    /**
     * Fare amount range on the dispatch detail's total_fare. A voucher with
     * no dispatch detail (fare not yet computed) only matches an unbounded
     * lower edge — it can never match a minimum amount.
     */
    private function applyAmountRangeFilter($query, array $filters): void
    {
        $min = $filters['amount_min'] ?? null;
        $max = $filters['amount_max'] ?? null;

        if ($min === null && $max === null) {
            return;
        }

        $query->whereHas('voucher_dispatch_detail', function ($q) use ($min, $max) {
            if ($min !== null && $min !== '') {
                $q->where('total_fare', '>=', (float) $min);
            }
            if ($max !== null && $max !== '') {
                $q->where('total_fare', '<=', (float) $max);
            }
        });
    }

    /**
     * Apply the zone filter to the delivery note query.
     *
     * A delivery note belongs to a zone when any of its stock-journal godown
     * entries reference a godown that is the zone itself or a child godown of
     * the zone (the same godown resolution logic used by
     * deliveryNoteGodownWiseReport()).
     */
    private function applyZoneFilter($query, array $filters): void
    {
        if (empty($filters['zone_id'])) {
            return;
        }

        $zoneId = (int) $filters['zone_id'];

        // Godowns belonging to the zone = the zone itself + child godowns.
        $zoneGodownIds = $this->resolveZoneGodownIds($zoneId);

        if (empty($zoneGodownIds)) {
            // Zone doesn't exist (or has no godowns) — match nothing.
            $query->whereRaw('1 = 0');

            return;
        }

        $query->whereHas(
            'stock_journal.stock_journal_entries.stock_journal_godown_entries',
            fn ($q) => $q->whereIn('stock_journal_godown_entries.godown_id', $zoneGodownIds)
        );
    }

    /**
     * Resolve the godown ids belonging to a zone — the zone itself plus its
     * child godowns (parent_id). Shared by the delivery-note godown-wise
     * report and the delivery-note zone filter so zone membership is defined
     * in exactly one place.
     */
    private function resolveZoneGodownIds(int $zoneId): array
    {
        return Godown::where(function ($q) use ($zoneId) {
            $q->where('id', $zoneId)
                ->orWhere('parent_id', $zoneId);
        })->pluck('id')->toArray();
    }

    /**
     * Apply the freight_status filter to the delivery note query.
     *
     * The status is derived from the dispatch-detail fare, not from whether a
     * freight bill exists:
     * - 'prepared': Dispatch details carry a computed fare — both the base
     *   freight charges and the total fare are filled in (> 0).
     * - 'pending' (default): No fare computed yet — no dispatch detail row,
     *   or either fare field is missing/zero.
     * - 'locked' (labelled Postponed on the Freight screen): the delivery has
     *   been locked with a reason (vehicle failure, uncertain situation, …),
     *   regardless of whether its fare is entered. 'postponed' is accepted as
     *   an alias for the same filter.
     * - 'all' or any other value: No filtering on freight status.
     */
    private function applyFreightStatusFilter($query, array $filters): void
    {
        $status = $filters['freight_status'] ?? 'pending';

        if ($status === 'locked' || $status === 'postponed') {
            $query->whereHas('delivery_lock');

            return;
        }

        if ($status === 'prepared') {
            // Prepared = both fare fields are filled in on the dispatch detail.
            $query->whereHas('voucher_dispatch_detail', function ($q) {
                $q->where('total_fare', '>', 0)
                    ->where('freight_charges', '>', 0);
            });
        } elseif ($status === 'pending') {
            // Pending = no computed fare yet (no dispatch detail row, or
            // either fare field missing/zero).
            $query->where(function ($q) {
                $q->whereDoesntHave('voucher_dispatch_detail')
                    ->orWhereHas('voucher_dispatch_detail', function ($q2) {
                        $q2->where(function ($q3) {
                            $q3->where('total_fare', '<=', 0)
                                ->orWhereNull('total_fare');
                        })->orWhere(function ($q3) {
                            $q3->where('freight_charges', '<=', 0)
                                ->orWhereNull('freight_charges');
                        });
                    });
            });
        }
        // 'all' — no additional filtering
    }

    public function godownWiseReport(?string $startDate = null, ?string $endDate = null): Collection
    {
        $godownData = [];

        $this->processStockJournalEntries(function ($voucher, $godownEntry, $godown, $movementType, $quantity) use (&$godownData) {
            $key = (string) $godown->id;

            if (! isset($godownData[$key])) {
                $godownData[$key] = $this->initGroupBucket([
                    'godownId' => $godown->id,
                    'godownName' => $godown->name,
                    'godownCode' => $godown->code,
                ]);
            }

            $this->accumulateEntry($godownData[$key], $voucher, $godownEntry, $godown, $movementType, $quantity, 'voucherDetails');
        }, 200, $startDate, $endDate);

        return new Collection($this->finalizeGroupedData($godownData));
    }

    public function zoneWiseReport(?string $startDate = null, ?string $endDate = null): Collection
    {
        // Get all zones and index by ID for fast lookup
        $zones = Godown::where('storage_unit_type', 'ZONE')->get()->keyBy('id');
        $zoneIds = $zones->keys()->toArray();

        // Get freight (sales) vouchers instead of delivery notes
        $zoneData = [];

        $this->processFreightVouchersInChunks(function ($freightVoucher) use (&$zoneData, $zoneIds, $zones) {
            // Each freight voucher references exactly one delivery note via voucher_references
            $reference = $freightVoucher->voucher_references->first();
            if (! $reference) {
                return;
            }

            $deliveryNote = $reference->reference_voucher;
            if (! $deliveryNote || ! $deliveryNote->stock_journal) {
                return;
            }

            $stockJournal = $deliveryNote->stock_journal;

            foreach ($stockJournal->stock_journal_entries as $entry) {
                foreach ($entry->stock_journal_godown_entries as $godownEntry) {
                    $godown = $godownEntry->godown;
                    if (! $godown) {
                        continue;
                    }

                    // Determine zone: godown itself is a zone, or its parent is a zone
                    $zone = null;
                    if (in_array($godown->id, $zoneIds)) {
                        $zone = $zones[$godown->id] ?? null;
                    } elseif ($godown->parent_id && in_array($godown->parent_id, $zoneIds)) {
                        $zone = $zones[$godown->parent_id] ?? null;
                    }

                    $key = $zone ? (string) $zone->id : 'unmapped';

                    if (! isset($zoneData[$key])) {
                        $zoneData[$key] = $this->initGroupBucket([
                            'zoneId' => $zone?->id,
                            'zoneName' => $zone?->name ?? 'Unmapped',
                            'zoneCode' => $zone?->code ?? null,
                        ]);
                    }

                    $movementType = $godownEntry->movement_type?->value ?? '';
                    $quantity = (float) ($godownEntry->actual_quantity ?? 0);

                    $this->accumulateFreightZoneEntry(
                        $zoneData[$key],
                        $freightVoucher,
                        $deliveryNote,
                        $godownEntry,
                        $godown,
                        $movementType,
                        $quantity,
                        'godownDetails'
                    );
                }
            }
        }, 200, $startDate, $endDate);

        return new Collection($this->finalizeGroupedData($zoneData));
    }

    /**
     * Delivery Note zone-wise report: groups delivery notes by zone using their
     * stock journal godown entries, showing dispatch details.
     */
    public function deliveryNoteZoneWiseReport(): Collection
    {
        $zones = Godown::where('storage_unit_type', 'ZONE')->get()->keyBy('id');
        $zoneIds = $zones->keys()->toArray();

        $zoneData = [];

        $this->processStockJournalEntries(function ($voucher, $godownEntry, $godown, $movementType, $quantity) use (&$zoneData, $zoneIds, $zones) {
            // Determine zone: godown itself is a zone, or its parent is a zone
            $zone = null;
            if (in_array($godown->id, $zoneIds)) {
                $zone = $zones[$godown->id] ?? null;
            } elseif ($godown->parent_id && in_array($godown->parent_id, $zoneIds)) {
                $zone = $zones[$godown->parent_id] ?? null;
            }

            $key = $zone ? (string) $zone->id : 'unmapped';

            if (! isset($zoneData[$key])) {
                $zoneData[$key] = $this->initGroupBucket([
                    'zoneId' => $zone?->id,
                    'zoneName' => $zone?->name ?? 'Unmapped',
                    'zoneCode' => $zone?->code ?? null,
                ]);
            }

            $this->accumulateEntry($zoneData[$key], $voucher, $godownEntry, $godown, $movementType, $quantity, 'godownDetails');
        });

        return new Collection($this->finalizeGroupedData($zoneData));
    }

    /**
     * Delivery Note godown-wise report: groups delivery notes by godown using their
     * stock journal godown entries, showing dispatch details.
     * When a zoneId is provided, only godowns belonging to that zone are included.
     * When a godownId is provided, only that specific godown is included.
     */
    public function deliveryNoteGodownWiseReport(?int $zoneId = null, ?int $godownId = null): Collection
    {
        if (! $zoneId && ! $godownId) {
            return new Collection;
        }

        // Determine which godowns to filter by
        $filteredGodownIds = [];

        if ($godownId) {
            // Specific godown selected
            $filteredGodownIds = [$godownId];
        } elseif ($zoneId) {
            // All godowns belonging to this zone (zone itself + child godowns)
            $filteredGodownIds = $this->resolveZoneGodownIds($zoneId);
        }

        $godownData = [];

        $this->processStockJournalEntries(function ($voucher, $godownEntry, $godown, $movementType, $quantity) use (&$godownData, $filteredGodownIds) {
            // Skip godowns not in the filtered list
            if (! in_array($godown->id, $filteredGodownIds)) {
                return;
            }

            $key = (string) $godown->id;

            if (! isset($godownData[$key])) {
                $godownData[$key] = $this->initGroupBucket([
                    'godownId' => $godown->id,
                    'godownName' => $godown->name,
                    'godownCode' => $godown->code,
                ]);
            }

            $this->accumulateEntry($godownData[$key], $voucher, $godownEntry, $godown, $movementType, $quantity, 'voucherDetails');
        });

        return new Collection($this->finalizeGroupedData($godownData));
    }

    // ---- Shared helpers ----

    /**
     * Base query for delivery notes with the eager-loaded stock journal hierarchy,
     * scoped to the user's fiscal year reporting period.
     *
     * When $startDate/$endDate are given they override the user's reporting-period
     * window (used by the dashboard, which always shows the whole fiscal year).
     *
     * The Voucher `default_order` global scope is disabled and rows are consumed
     * via chunkById() so reports stay bounded in memory — hydrating the whole
     * period at once previously exhausted PHP's memory_limit on large data sets.
     */
    private function getDeliveryNotesWithStockJournalsQuery(?string $startDate = null, ?string $endDate = null): Builder
    {
        [$fiscalYearId, $defaultStart, $defaultEnd] = $this->getUserFiscalYearPeriod();

        return Voucher::query()
            ->withoutGlobalScope('default_order')
            ->with([
                'stock_journal.stock_journal_entries.stock_item',
                'stock_journal.stock_journal_entries.stock_unit',
                'stock_journal.stock_journal_entries.stock_journal_godown_entries.godown',
                'voucher_dispatch_detail',
                'voucher_party',
            ])
            ->where('vouchers.voucher_type_id', $this->deliverNoteVoucherTypeID)
            ->notVoided()
            ->whereNotNull('vouchers.stock_journal_id')
            ->where('vouchers.fiscal_year_id', $fiscalYearId)
            ->whereBetween('vouchers.voucher_date', [$startDate ?? $defaultStart, $endDate ?? $defaultEnd]);
    }

    /**
     * Base query for freight (sales) vouchers with eager-loaded referenced delivery
     * note data (stock journal hierarchy, dispatch details, party) for zone-wise
     * and transporter-wise reporting.
     *
     * When $startDate/$endDate are given they override the user's reporting-period
     * window (used by the dashboard, which always shows the whole fiscal year).
     *
     * The Voucher `default_order` global scope is disabled and rows are consumed
     * via chunkById() so reports stay bounded in memory. Ordering is irrelevant
     * here — consumers accumulate into buckets (transporter-wise re-sorts by
     * voucher number at the end).
     */
    private function getFreightVouchersWithReferencedDataQuery(?string $startDate = null, ?string $endDate = null): Builder
    {
        [$fiscalYearId, $defaultStart, $defaultEnd] = $this->getUserFiscalYearPeriod();

        return Voucher::query()
            ->withoutGlobalScope('default_order')
            ->with([
                'voucher_references.reference_voucher.stock_journal.stock_journal_entries.stock_item',
                'voucher_references.reference_voucher.stock_journal.stock_journal_entries.stock_unit',
                'voucher_references.reference_voucher.stock_journal.stock_journal_entries.stock_journal_godown_entries.godown',
                'voucher_references.reference_voucher.voucher_dispatch_detail',
                'voucher_references.reference_voucher.voucher_party',
                'voucher_party',
            ])
            ->where('vouchers.module', 'freight')
            ->where('vouchers.voucher_type_id', $this->salesVoucherTypeID)
            ->notVoided()
            ->where('vouchers.fiscal_year_id', $fiscalYearId)
            ->whereBetween('vouchers.voucher_date', [$startDate ?? $defaultStart, $endDate ?? $defaultEnd]);
    }

    /**
     * Get the user's fiscal year period (start + end dates) from their user_fiscal_year record.
     * This is the same pattern used by DayBookService, allowing the ReportingPeriod component
     * to control the date range shown in reports.
     *
     * @return array{0: int, 1: string, 2: string} [fiscal_year_id, start_date, end_date]
     */
    private function getUserFiscalYearPeriod(): array
    {

        $userFiscalYear = auth()->guard()->user()->user_fiscal_year()->first();
        if (! $userFiscalYear) {
            throw new \Exception('UserFiscalYear not set for the user.');
        }

        return [
            (int) $userFiscalYear->fiscal_year_id,
            $userFiscalYear->start_date,
            $userFiscalYear->end_date,
        ];
    }

    /**
     * Stream delivery notes through the callback in bounded chunks, so peak
     * memory stays flat regardless of how much data the reporting period holds.
     * Callback receives: (Voucher $voucher, StockJournalGodownEntry $entry, Godown $godown, string $movementType, float $quantity)
     */
    private function processStockJournalEntries(callable $callback, int $chunkSize = 200, ?string $startDate = null, ?string $endDate = null): void
    {
        $this->getDeliveryNotesWithStockJournalsQuery($startDate, $endDate)
            ->chunkById($chunkSize, function ($vouchers) use ($callback) {
                foreach ($vouchers as $voucher) {
                    $stockJournal = $voucher->stock_journal;
                    if (! $stockJournal) {
                        continue;
                    }

                    foreach ($stockJournal->stock_journal_entries as $entry) {
                        foreach ($entry->stock_journal_godown_entries as $godownEntry) {
                            $godown = $godownEntry->godown;
                            if (! $godown) {
                                continue;
                            }

                            $movementType = $godownEntry->movement_type?->value ?? '';
                            $quantity = (float) ($godownEntry->actual_quantity ?? 0);

                            $callback($voucher, $godownEntry, $godown, $movementType, $quantity);
                        }
                    }
                }
            });
    }

    /**
     * Stream freight (sales) vouchers through the callback in bounded chunks.
     * Callback receives: (Voucher $freightVoucher)
     */
    private function processFreightVouchersInChunks(callable $callback, int $chunkSize = 200, ?string $startDate = null, ?string $endDate = null): void
    {
        $this->getFreightVouchersWithReferencedDataQuery($startDate, $endDate)
            ->chunkById($chunkSize, function ($freightVouchers) use ($callback) {
                foreach ($freightVouchers as $freightVoucher) {
                    $callback($freightVoucher);
                }
            });
    }

    /**
     * Initialize a group bucket with default aggregate fields plus identifier fields.
     */
    private function initGroupBucket(array $identifiers): array
    {
        return array_merge($identifiers, [
            'totalEntries' => 0,
            'totalInwardQuantity' => 0,
            'totalOutwardQuantity' => 0,
            'totalClosingQuantity' => 0,
            'totalInwardBillingQuantity' => 0,
            'totalOutwardBillingQuantity' => 0,
            'totalBillingClosingQuantity' => 0,
            'totalAmount' => 0,
            '_voucher_ids' => [],
        ]);
    }

    /**
     * Accumulate a stock journal godown entry into a group bucket.
     */
    private function accumulateEntry(array &$bucket, $voucher, $godownEntry, $godown, string $movementType, float $quantity, string $detailKey): void
    {
        $billingQty = (float) ($godownEntry->billing_quantity ?? 0);
        $stockEntry = $godownEntry->stock_journal_entry;
        $stockUnit = $stockEntry?->stock_unit;

        if ($movementType === 'in') {
            $bucket['totalInwardQuantity'] += $quantity;
            $bucket['totalInwardBillingQuantity'] += $billingQty;
        } elseif ($movementType === 'out') {
            $bucket['totalOutwardQuantity'] += $quantity;
            $bucket['totalOutwardBillingQuantity'] += $billingQty;
        }

        $bucket['totalAmount'] += (float) ($godownEntry->amount ?? 0);
        $bucket['_voucher_ids'][] = $voucher->id;

        $dispatch = $voucher->voucher_dispatch_detail;

        $bucket[$detailKey][] = [
            'voucherId' => $voucher->id,
            'voucherNo' => $voucher->voucher_no,
            'voucherDate' => $voucher->voucher_date?->format('Y-m-d'),
            'partyName' => $voucher->voucher_party?->name,
            'itemId' => $stockEntry?->stock_item_id,
            'itemName' => $stockEntry?->stock_item?->name,
            'unitCode' => $stockUnit?->code,
            'unitName' => $stockUnit?->name,
            'noOfDecimalPlaces' => $stockUnit?->no_of_decimal_places,
            'movementType' => $movementType,
            'actualQuantity' => $quantity,
            'billingQuantity' => $billingQty,
            'amount' => (float) ($godownEntry->amount ?? 0),
            'godownName' => $godown->name,
            'carrierName' => $dispatch?->carrier_name,
            'motorVehicleNo' => $dispatch?->motor_vehicle_no,
            'dispatchedThrough' => $dispatch?->dispatched_through,
            'source' => $dispatch?->source,
            'destination' => $dispatch?->destination,
            'billOfLadingNo' => $dispatch?->bill_of_lading_no,
            'billOfLadingDate' => $dispatch?->bill_of_lading_date?->format('Y-m-d'),
            'receiptDocNo' => $dispatch?->receipt_doc_no,
            'weight' => (float) ($dispatch?->weight ?? 0),
            'volume' => (float) ($dispatch?->volume ?? 0),
            'paymentStatus' => $voucher->payment_status,
        ];
    }

    /**
     * Accumulate a stock journal godown entry for the freight zone-wise report.
     * Uses the freight (sales) voucher for metadata (ID, no, date, party, payment status)
     * and the referenced delivery note for dispatch details and stock journal data.
     */
    private function accumulateFreightZoneEntry(array &$bucket, $freightVoucher, $deliveryNote, $godownEntry, $godown, string $movementType, float $quantity, string $detailKey): void
    {
        $billingQty = (float) ($godownEntry->billing_quantity ?? 0);
        $stockEntry = $godownEntry->stock_journal_entry;
        $stockUnit = $stockEntry?->stock_unit;

        if ($movementType === 'in') {
            $bucket['totalInwardQuantity'] += $quantity;
            $bucket['totalInwardBillingQuantity'] += $billingQty;
        } elseif ($movementType === 'out') {
            $bucket['totalOutwardQuantity'] += $quantity;
            $bucket['totalOutwardBillingQuantity'] += $billingQty;
        }

        $bucket['totalAmount'] += (float) ($godownEntry->amount ?? 0);
        $bucket['_voucher_ids'][] = $freightVoucher->id;

        // Dispatch details come from the delivery note, not the freight voucher
        $dispatch = $deliveryNote->voucher_dispatch_detail;

        $bucket[$detailKey][] = [
            'voucherId' => $freightVoucher->id,
            'voucherNo' => $freightVoucher->voucher_no,
            'voucherDate' => $freightVoucher->voucher_date?->format('Y-m-d'),
            'partyName' => $freightVoucher->voucher_party?->name,
            'itemId' => $stockEntry?->stock_item_id,
            'itemName' => $stockEntry?->stock_item?->name,
            'unitCode' => $stockUnit?->code,
            'unitName' => $stockUnit?->name,
            'noOfDecimalPlaces' => $stockUnit?->no_of_decimal_places,
            'movementType' => $movementType,
            'actualQuantity' => $quantity,
            'billingQuantity' => $billingQty,
            'amount' => (float) ($godownEntry->amount ?? 0),
            'godownName' => $godown->name,
            'carrierName' => $dispatch?->carrier_name,
            'motorVehicleNo' => $dispatch?->motor_vehicle_no,
            'dispatchedThrough' => $dispatch?->dispatched_through,
            'source' => $dispatch?->source,
            'destination' => $dispatch?->destination,
            'billOfLadingNo' => $dispatch?->bill_of_lading_no,
            'billOfLadingDate' => $dispatch?->bill_of_lading_date?->format('Y-m-d'),
            'receiptDocNo' => $dispatch?->receipt_doc_no,
            'weight' => (float) ($dispatch?->weight ?? 0),
            'volume' => (float) ($dispatch?->volume ?? 0),
            'paymentStatus' => $freightVoucher->payment_status,
        ];
    }

    /**
     * Finalize grouped data: compute unique voucher count, closing quantity, remove internal tracking.
     */
    private function finalizeGroupedData(array $groupedData): array
    {
        $result = [];
        foreach ($groupedData as $data) {
            $data['totalEntries'] = count($data['_voucher_ids']);
            $data['totalClosingQuantity'] = $data['totalInwardQuantity'] - $data['totalOutwardQuantity'];
            $data['totalBillingClosingQuantity'] = $data['totalInwardBillingQuantity'] - $data['totalOutwardBillingQuantity'];
            unset($data['_voucher_ids']);
            $result[] = $data;
        }

        return $result;
    }

    public function transporterWiseReport(): Collection
    {
        [$fiscalYearId, $startDate, $endDate] = $this->getUserFiscalYearPeriod();

        $queryBuilder = Voucher::with($this->defaultResource)
            ->where('vouchers.module', 'freight')
            ->notVoided()
            ->where('vouchers.fiscal_year_id', $fiscalYearId)
            ->whereBetween('vouchers.voucher_date', [$startDate, $endDate])
            ->leftJoin('voucher_references', 'voucher_references.voucher_id', '=', 'vouchers.id')
            ->leftJoin('vouchers as ref_voucher', 'ref_voucher.id', '=', 'voucher_references.ref_voucher_id')
            ->orderBy('vouchers.created_at', 'desc')
            ->select(
                'vouchers.*',
                'ref_voucher.voucher_no as referenced_voucher_no',
                'voucher_references.type as reference_type'
            );

        $vouchers = $queryBuilder->get();

        // Attach computed ledger info (party/transaction ledger, amount,
        // payment status) in bulk — a handful of grouped queries for the whole
        // result set instead of the per-voucher attachLedgerInfo() N+1.
        return $this->voucherService->attachListInfo($vouchers);
    }

    public function transporterItemWiseReport(?string $startDate = null, ?string $endDate = null): Collection
    {
        // Get freight vouchers with referenced delivery note data including stock journal items and dispatch details
        $transporterData = [];

        $this->processFreightVouchersInChunks(function ($freightVoucher) use (&$transporterData) {
            // Each freight voucher references exactly one delivery note via voucher_references
            $reference = $freightVoucher->voucher_references->first();
            if (! $reference) {
                return;
            }

            $deliveryNote = $reference->reference_voucher;
            if (! $deliveryNote || ! $deliveryNote->stock_journal) {
                return;
            }

            $dispatch = $deliveryNote->voucher_dispatch_detail;
            $transporterName = $dispatch?->carrier_name ?? 'Unknown';
            $vehicleNumber = $dispatch?->motor_vehicle_no ?? '';
            $source = $dispatch?->source ?? '';
            $destination = $dispatch?->destination ?? '';
            $voucherId = $freightVoucher->id;
            $voucherNo = $freightVoucher->voucher_no;
            $voucherDate = $freightVoucher->voucher_date?->format('Y-m-d');
            $partyName = $freightVoucher->voucher_party?->name ?? $deliveryNote->voucher_party?->name ?? '';
            $paymentStatus = $freightVoucher->payment_status;
            $totalFare = (float) ($dispatch?->total_fare ?? 0);

            $stockJournal = $deliveryNote->stock_journal;

            foreach ($stockJournal->stock_journal_entries as $entry) {
                $itemName = $entry->stock_item?->name ?? 'Unknown';
                $unitCode = $entry->stock_unit?->code ?? '';
                $noOfDecimalPlaces = $entry->stock_unit?->no_of_decimal_places ?? 2;
                $actualQuantity = (float) ($entry->actual_quantity ?? 0);
                $billingQuantity = (float) ($entry->billing_quantity ?? 0);
                $amount = (float) ($entry->amount ?? 0);

                // Group by transporter name
                $transporterKey = $transporterName;

                if (! isset($transporterData[$transporterKey])) {
                    $transporterData[$transporterKey] = [
                        'transporterName' => $transporterName,
                        'vehicleNumber' => $vehicleNumber,
                        'totalVouchers' => 0,
                        'totalQuantity' => 0,
                        'totalAmount' => 0,
                        'entries' => [],
                    ];
                }

                $transporterData[$transporterKey]['totalQuantity'] += $actualQuantity;
                $transporterData[$transporterKey]['totalAmount'] += $amount;

                // Each stock journal entry becomes a flat row with item name visible
                $transporterData[$transporterKey]['entries'][] = [
                    'voucherId' => $voucherId,
                    'voucherNo' => $voucherNo,
                    'voucherDate' => $voucherDate,
                    'partyName' => $partyName,
                    'source' => $source,
                    'destination' => $destination,
                    'vehicleNumber' => $vehicleNumber,
                    'carrierName' => $transporterName,
                    'itemName' => $itemName,
                    'unitCode' => $unitCode,
                    'noOfDecimalPlaces' => $noOfDecimalPlaces,
                    'actualQuantity' => $actualQuantity,
                    'billingQuantity' => $billingQuantity,
                    'amount' => $amount,
                    'paymentStatus' => $paymentStatus,
                    'totalFare' => $totalFare,
                ];
            }
        }, 200, $startDate, $endDate);

        // Sort entries by voucher within each transporter so items from same invoice stay together
        $result = [];
        foreach ($transporterData as $key => $data) {
            // Sort entries by voucher no so items from same invoice are adjacent
            usort($data['entries'], function ($a, $b) {
                return strcmp($a['voucherNo'] ?? '', $b['voucherNo'] ?? '');
            });

            // Count unique vouchers
            $seenVouchers = [];
            foreach ($data['entries'] as $entry) {
                $seenVouchers[$entry['voucherNo']] = true;
            }
            $data['totalVouchers'] = count($seenVouchers);
            $data['entries'] = array_values($data['entries']);
            $result[] = $data;
        }

        return new Collection($result);
    }

    public function vehicleWiseReport(): Collection
    {
        // Implement the logic for vehicle wise report
        // Return a collection of results
        return collect(); // Placeholder
    }

    public function billingPreferenceReport(): Collection
    {
        // Implement the logic for billing preference report
        // Return a collection of results
        return collect(); // Placeholder
    }

    public function voucherWiseReport(): Collection
    {
        [$fiscalYearId, $startDate, $endDate] = $this->getUserFiscalYearPeriod();

        $queryBuilder = Voucher::with($this->defaultResource)
            ->where('vouchers.module', 'freight')
            ->notVoided()
            ->where('vouchers.fiscal_year_id', $fiscalYearId)
            ->whereBetween('vouchers.voucher_date', [$startDate, $endDate])
            ->leftJoin('voucher_references', 'voucher_references.voucher_id', '=', 'vouchers.id')
            ->leftJoin('vouchers as ref_voucher', 'ref_voucher.id', '=', 'voucher_references.ref_voucher_id')
            ->orderBy('vouchers.created_at', 'desc')
            ->select(
                'vouchers.*',
                'ref_voucher.voucher_no as referenced_voucher_no',
                'voucher_references.type as reference_type'
            );

        $vouchers = $queryBuilder->get();

        // Attach computed ledger info (party/transaction ledger, amount,
        // payment status) in bulk — a handful of grouped queries for the whole
        // result set instead of the per-voucher attachLedgerInfo() N+1.
        return $this->voucherService->attachListInfo($vouchers);
    }

    public function getById(int $id): ?Voucher
    {
        // Freight bills are vouchers (module = freight); the scaffold `freights`
        // table this used to read does not exist.
        return $this->voucherService->getById($id);
    }

    /**
     * Create a freight (sales) voucher linked to a delivery note.
     *
     * Pipeline flow: validate delivery note → check existing freight →
     * handle duplicates → build voucher data → store → return.
     */
    public function store(array $data): Voucher
    {
        $deliveryNoteId = $data['delivery_note_id'] ?? null;
        if (! $deliveryNoteId) {
            throw new \Exception('Delivery Note ID is required to create Freight record.');
        }

        // The dispatch-detail sync and the sales-voucher creation must be atomic:
        // if voucher creation fails, the dispatch detail must not stay updated.
        // (VoucherService::store() opens its own nested transaction, which Laravel
        // handles via a savepoint inside this one.)
        return DB::transaction(function () use ($data, $deliveryNoteId) {
            // Pipeline Step 1: Fetch and validate the delivery note
            $deliveryNote = $this->validateDeliveryNoteStep($deliveryNoteId);

            // Pipeline Step 2: Persist the freight form's dispatch values (transporter,
            // vehicle, weight, rate, charges, total fare) onto the delivery note's
            // voucher_dispatch_details — otherwise Dispatch Details stay stale and the
            // freight bill is built from outdated fare data.
            $this->syncDispatchDetailFromFreightStep($deliveryNote, $data);

            // Re-read the dispatch detail so the voucher entries and duplicate check
            // below use the fare the user actually entered on the freight screen.
            $dispatchDetail = VoucherDispatchDetail::where('voucher_id', $deliveryNote->id)->first();

            // Pipeline Step 3: Check for existing freight reference (duplicate handling)
            $existingVoucher = $this->checkExistingFreightStep($deliveryNoteId, $dispatchDetail);
            if ($existingVoucher) {
                return $existingVoucher;
            }

            // Pipeline Step 4: Build and store the sales voucher
            return $this->buildAndStoreVoucherStep($deliveryNote, $dispatchDetail, $deliveryNoteId);
        });
    }

    /**
     * Persist the freight bill's dispatch/freight fields onto the delivery note's
     * voucher_dispatch_detail record (create when missing, update when present).
     *
     * The delivery note owns the dispatch details; the freight screen edits the
     * same fields (transporter, vehicle, weight, rate, charges, total fare), so
     * they must be written back here — otherwise the Dispatch Details shown on
     * the delivery note and in the freight reports never reflect the freight bill.
     */
    protected function syncDispatchDetailFromFreightStep(Voucher $deliveryNote, array $data): void
    {
        $existing = $deliveryNote->voucher_dispatch_detail;

        // Fare fields the freight form can legitimately leave at 0 (e.g. when they
        // were entered only via the Dispatch Details dialog). A 0/empty value from
        // the freight form must never clobber a rate/fare already saved on the
        // delivery note — the dialog is the authoritative source for these and the
        // freight bill amount is derived from them.
        $fareFields = [
            'rate',
            'sender_rate',
            'total_fare',
            'freight_charges',
            'sender_freight_charges',
            'discount',
            'loading_charges',
            'unloading_charges',
            'packing_charges',
            'insurance_charges',
            'other_charges',
        ];

        $dispatchData = array_filter([
            'carrier_name' => $data['transporter'] ?? null,
            'motor_vehicle_no' => $data['vehicle_number'] ?? null,
            'source' => $data['source'] ?? null,
            'destination' => $data['destination'] ?? null,
            'quantity' => $data['quantity'] ?? null,
            'weight' => $data['weight'] ?? null,
            'weight_unit_id' => $data['weight_unit_id'] ?? null,
            'volume' => $data['volume'] ?? null,
            'volume_unit_id' => $data['volume_unit_id'] ?? null,
            'distance' => $data['distance'] ?? null,
            'distance_unit_id' => $data['distance_unit_id'] ?? null,
            'freight_basis' => $data['freight_basis'] ?? null,
            'rate' => $data['rate'] ?? null,
            'sender_rate' => $data['sender_rate'] ?? null,
            'rate_unit_id' => $data['rate_unit_id'] ?? null,
            'loading_charges' => $data['loading_charges'] ?? null,
            'unloading_charges' => $data['unloading_charges'] ?? null,
            'packing_charges' => $data['packing_charges'] ?? null,
            'insurance_charges' => $data['insurance_charges'] ?? null,
            'other_charges' => $data['other_charges'] ?? null,
            'freight_charges' => $data['freight_charges'] ?? null,
            'sender_freight_charges' => $data['sender_freight_charges'] ?? null,
            'total_fare' => $data['total_fare'] ?? null,
            'discount' => $data['discount'] ?? null,
        ], function ($value, $key) use ($existing, $fareFields) {
            if ($value === null || $value === '') {
                return false;
            }

            // Preserve an existing non-zero fare when the freight form sends 0 for
            // a fare field (the form's rate defaults to 0 when never touched).
            if (in_array($key, $fareFields, true)
                && (float) $value == 0
                && $existing
                && (float) ($existing->{$key} ?? 0) > 0
            ) {
                return false;
            }

            return true;
        }, ARRAY_FILTER_USE_BOTH);

        if (empty($dispatchData)) {
            return;
        }

        $dispatchData['voucher_id'] = $deliveryNote->id;

        $rules = (new VoucherDispatchDetailRequest)->rules();
        $validated = Validator::make($dispatchData, $rules)->validate();

        if ($existing) {
            $this->voucherDispatchDetailService->update($validated, $existing->id);
        } else {
            $this->voucherDispatchDetailService->store($validated);
        }
    }

    /**
     * Step 1: Validate the delivery note exists and return it.
     */
    protected function validateDeliveryNoteStep(int $deliveryNoteId): Voucher
    {
        $deliveryNote = $this->voucherService->getById($deliveryNoteId);
        if (! $deliveryNote) {
            throw new \Exception('Delivery Note not found with ID: '.$deliveryNoteId);
        }

        return $deliveryNote;
    }

    /**
     * Step 2: Check if a freight record already exists for this delivery note.
     * If the amount matches, return the existing voucher (idempotent).
     * If the amount differs, delete the old one and allow re-creation.
     * Returns the existing voucher or null if no conflict.
     */
    protected function checkExistingFreightStep(int $deliveryNoteId, $dispatchDetail): ?Voucher
    {
        $deliverNoteAsReferences = $this->voucherReferenceService->getByReferenceVoucherId($deliveryNoteId);

        $existingFreightReference = $deliverNoteAsReferences->first(function ($reference) {
            $refVoucher = $this->voucherService->getById($reference->voucher_id);

            return $refVoucher && $refVoucher->module === 'freight'
                && $refVoucher->voucher_type_id === $this->salesVoucherTypeID;
        });

        if (! $existingFreightReference) {
            return null;
        }

        $salesVoucher = $this->voucherService->getById($existingFreightReference->voucher_id);

        // If amount matches latest dispatch detail, return existing as idempotent response
        if ($salesVoucher->amount == $dispatchDetail->total_fare) {
            return $salesVoucher->load('company');
        }

        // Amount changed — delete old sales voucher and associated records
        $salesVoucher->voucher_entries->each(fn ($entry) => $entry->delete());
        $salesVoucher->voucher_references->each(fn ($reference) => $reference->delete());
        $salesVoucher->delete();

        return null;
    }

    /**
     * Step 3: Build the sales voucher payload and store it.
     */
    protected function buildAndStoreVoucherStep(Voucher $deliveryNote, $dispatchDetail, int $deliveryNoteId): Voucher
    {
        $salesAccountLedger = $this->accountLedgerService->getById($this->salesAccountLedgerID);
        if (! $salesAccountLedger) {
            throw new \Exception('Sales Account Ledger not found with ID: '.$this->salesAccountLedgerID);
        }

        $salesVoucherData = [
            'voucher_type_id' => $this->salesVoucherTypeID,
            'voucher_date' => date('Y-m-d'),
            'company_id' => $deliveryNote->company_id,
            'fiscal_year_id' => $deliveryNote->fiscal_year_id,
            'module' => 'freight',
            'reference_no' => $deliveryNote->voucher_no,
            'reference_date' => $deliveryNote->voucher_date,
            'remarks' => 'being the payment received towards freight charges pertaining to Delivery Note ID : '
                .$deliveryNoteId.' dated '.date_format($deliveryNote->voucher_date, 'd-M-Y'),
            'party_ledger' => $deliveryNote->party_ledger,
            'transaction_ledger' => [
                'id' => $salesAccountLedger->id,
                'name' => $salesAccountLedger->name,
                'code' => $salesAccountLedger->code,
                'account_group_id' => $salesAccountLedger->account_group_id,
            ],
            'voucher_entries' => [
                [
                    'entry_order' => 1,
                    'account_ledger_id' => $salesAccountLedger->id,
                    'debit' => 0,
                    'credit' => $dispatchDetail->total_fare ?? 0,
                ],
                [
                    'entry_order' => 2,
                    'account_ledger_id' => $deliveryNote->party_ledger['id'],
                    'debit' => $dispatchDetail->total_fare ?? 0,
                    'credit' => 0,
                ],
            ],
            'voucher_reference' => [
                'ref_voucher_id' => $deliveryNoteId,
                'type' => 'freight',
            ],
        ];

        $voucherRules = (new VoucherRequest)->rules();
        $validatedVoucherData = Validator::make($salesVoucherData, $voucherRules)->validate();

        $salesVoucherStored = $this->voucherService->store($validatedVoucherData);
        $salesVoucher = $this->voucherService->getById($salesVoucherStored->id);

        return $salesVoucher->load('company');
    }

    /**
     * Create a receipt voucher for a freight payment received against a delivery note.
     *
     * Modeled on buildAndStoreVoucherStep(): the delivery note is the source for
     * company/fiscal year, party ledger and reference info, and the voucher is
     * validated against VoucherRequest rules before being stored.
     *
     * The receipt is linked back to the delivery note with a `freight_payment`
     * reference (the same type used by the freight payment lookups in
     * ReceiptVoucherService / PaymentService), so it is recognised as a payment.
     *
     * Expected input keys:
     * - delivery_note_id (required)
     * - transaction_ledger_id (required) — cash/bank ledger receiving the money
     * - amount (optional, defaults to the dispatch detail total_fare)
     * - receipt_date, payment_mode, remarks (optional)
     */
    public function payment_voucher(array $data): Voucher
    {
        $deliveryNoteId = $data['delivery_note_id'] ?? null;
        if (! $deliveryNoteId) {
            throw new \Exception('Delivery Note ID is required to create a freight receipt voucher.');
        }

        $deliveryNote = $this->voucherService->getById($deliveryNoteId);
        if (! $deliveryNote instanceof Voucher) {
            throw new \Exception('Delivery Note not found with ID: '.$deliveryNoteId);
        }

        // The cash/bank ledger receiving the payment (from the freight payment form)
        $transactionLedgerId = $data['transaction_ledger_id'] ?? null;
        $transactionLedger = $transactionLedgerId
            ? $this->accountLedgerService->getById((int) $transactionLedgerId)
            : null;
        if (! $transactionLedger instanceof AccountLedger) {
            throw new \Exception('Transaction (cash/bank) ledger is required to create the freight receipt voucher.');
        }

        // Default to the full dispatch fare unless a (partial) amount is provided
        $amount = $data['amount'] ?? null;
        if ($amount === null || $amount === '') {
            $dispatchDetail = VoucherDispatchDetail::where('voucher_id', $deliveryNote->id)->first();
            $amount = $dispatchDetail->total_fare ?? 0;
        }
        $amount = (float) $amount;

        $receiptVoucherData = [
            'voucher_type_id' => $this->receiptVoucherTypeID,
            'voucher_date' => $data['receipt_date'] ?? date('Y-m-d'),
            'company_id' => $deliveryNote->company_id,
            'fiscal_year_id' => $deliveryNote->fiscal_year_id,
            'module' => 'receipt_voucher',
            'reference_no' => $deliveryNote->voucher_no,
            'reference_date' => $deliveryNote->voucher_date,
            'remarks' => $data['remarks'] ?? $data['remark'] ?? 'being the payment received towards freight charges pertaining to Delivery Note ID : '
                .$deliveryNoteId.' dated '.date_format($deliveryNote->voucher_date, 'd-M-Y'),
            'payment_mode' => $data['payment_mode'] ?? null,
            'party_ledger' => $deliveryNote->party_ledger,
            'transaction_ledger' => [
                'id' => $transactionLedger->id,
                'name' => $transactionLedger->name,
                'code' => $transactionLedger->code,
                'account_group_id' => $transactionLedger->account_group_id,
            ],
            'voucher_entries' => [
                [
                    'entry_order' => 1,
                    'account_ledger_id' => $transactionLedger->id,
                    'debit' => $amount,
                    'credit' => 0,
                ],
                [
                    'entry_order' => 2,
                    'account_ledger_id' => $deliveryNote->party_ledger['id'],
                    'debit' => 0,
                    'credit' => $amount,
                ],
            ],
            'voucher_reference' => [
                'ref_voucher_id' => $deliveryNoteId,
                'type' => 'freight_payment',
            ],
        ];

        $voucherRules = (new VoucherRequest)->rules();
        $validatedVoucherData = Validator::make($receiptVoucherData, $voucherRules)->validate();

        $receiptVoucherStored = $this->voucherService->store($validatedVoucherData);
        $receiptVoucher = $this->voucherService->getById($receiptVoucherStored->id);

        return $receiptVoucher->load('company');
    }

    /**
     * Persist only the lock columns on the voucher.
     *
     * Deliberately a query-builder update instead of $voucher->update():
     * VoucherService::getById() → attachLedgerInfo() assigns a computed
     * `amount` attribute (exposed through the model's $appends accessor) and
     * vouchers has no amount column, so saving the model instance would try to
     * write that phantom column and fail.
     */

    /**
     * Fetch the voucher to lock/unlock and make sure it is a delivery note —
     * the Freight screen only manages delivery notes, so any other voucher
     * type is rejected instead of silently recording a lock on it.
     */
    protected function resolveDeliveryNote(int $id): Voucher
    {
        $voucher = $this->voucherService->getById($id);

        if (! $voucher instanceof Voucher) {
            abort(404, 'Delivery Note not found with ID: '.$id);
        }

        if ((int) $voucher->getAttribute('voucher_type_id') !== (int) $this->deliverNoteVoucherTypeID) {
            abort(422, 'Only delivery notes can be locked or unlocked.');
        }

        return $voucher;
    }

    public function update(array $data, int $id): Voucher
    {
        return $this->voucherService->update($data, $id);
    }

    public function delete(int $id): bool
    {
        return $this->voucherService->delete($id);
    }
}
