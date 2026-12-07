<?php

namespace Modules\StockSummary\Tests\Feature;

use Illuminate\Validation\ValidationException;
use Modules\FiscalYear\Models\FiscalYear;
use Modules\Godown\Models\Godown;
use Modules\StockItem\Models\StockItem;
use Modules\StockJournal\Models\StockJournal;
use Modules\StockJournalEntry\Models\StockJournalEntry;
use Modules\StockJournalGodownEntry\Models\StockJournalGodownEntry;
use Modules\StockSummary\Services\StockSummaryService;
use Modules\StockUnit\Models\StockUnit;
use Modules\User\Models\User;
use Modules\UserFiscalYear\Models\UserFiscalYear;
use Modules\UserFiscalYear\Services\UserFiscalYearService;
use Modules\Voucher\Models\Voucher;
use Modules\VoucherCategory\Models\VoucherCategory;
use Modules\VoucherType\Models\VoucherType;

/**
 * Create a stock movement voucher (voucher → stock journal → entry → godown
 * entry) for the periodic stock report tests.
 */
function createPeriodicStockMovement(
    string $voucherNo,
    string $voucherDate,
    StockItem $item,
    StockUnit $unit,
    Godown $godown,
    int $fiscalYearId,
    float $quantity,
    float $rate,
    VoucherType $voucherType,
    string $movementType = 'in',
): Voucher {
    $amount = round($quantity * $rate, 2);

    $voucher = Voucher::create([
        'voucher_no' => $voucherNo,
        'voucher_date' => $voucherDate,
        'voucher_type_id' => $voucherType->id,
        'fiscal_year_id' => $fiscalYearId,
        'company_id' => 1,
        'module' => 'sales',
        'status' => 'active',
    ]);

    $journal = StockJournal::create([
        'journal_no' => $voucherNo,
        'journal_date' => $voucherDate,
        'type' => $movementType === 'in' ? 'PURCHASE' : 'SALE',
        'remarks' => 'Periodic report test',
    ]);
    $voucher->update(['stock_journal_id' => $journal->id]);

    $entry = StockJournalEntry::create([
        'stock_journal_id' => $journal->id,
        'entry_order' => 1,
        'stock_item_id' => $item->id,
        'stock_unit_id' => $unit->id,
        'actual_quantity' => $quantity,
        'billing_quantity' => $quantity,
        'rate' => $rate,
        'rate_unit_id' => $unit->id,
        'amount' => $amount,
        'movement_type' => $movementType,
    ]);

    StockJournalGodownEntry::create([
        'stock_journal_entry_id' => $entry->id,
        'entry_order' => 1,
        'godown_id' => $godown->id,
        'actual_quantity' => $quantity,
        'billing_quantity' => $quantity,
        'rate' => $rate,
        'amount' => $amount,
        'movement_type' => $movementType,
    ]);

    return $voucher;
}

beforeEach(function () {
    $this->user = User::create([
        'name' => 'Periodic Stock Test User',
        'email' => 'periodic-stock-test@example.com',
        'password' => 'password',
    ]);
    $this->actingAs($this->user);

    $this->fiscalYear = FiscalYear::create([
        'name' => 'FY 2025-26',
        'start_date' => '2025-04-01',
        'end_date' => '2026-03-31',
        'status' => 'active',
        'company_id' => 1,
    ]);

    $this->userFiscalYear = UserFiscalYear::create([
        'user_id' => $this->user->id,
        'fiscal_year_id' => $this->fiscalYear->id,
        'start_date' => '2025-04-01',
        'end_date' => '2026-03-31',
    ]);

    $this->unit = StockUnit::create([
        'name' => 'Kilogram',
        'code' => 'KG',
        'no_of_decimal_places' => 2,
    ]);
    $this->godown = Godown::create(['name' => 'Main Godown', 'code' => 'MAIN']);
    $this->item = StockItem::create(['name' => 'Item A', 'code' => 'ITEMA', 'stock_unit_id' => $this->unit->id]);
    $this->itemB = StockItem::create(['name' => 'Item B', 'code' => 'ITEMB', 'stock_unit_id' => $this->unit->id]);

    $this->category = VoucherCategory::create(['name' => 'System', 'code' => 'SYS']);
    $this->saleType = VoucherType::create([
        'name' => 'Sales',
        'code' => 'SALE',
        'voucher_category_id' => $this->category->id,
        'is_system' => true,
    ]);

    $this->service = new StockSummaryService(new UserFiscalYearService);
});

test('periodicStockReport() breaks movement into monthly buckets with a carried opening balance', function () {
    // Before the window: +100 @10 → opening for May = 100 / 1000.
    createPeriodicStockMovement('PRE-0001', '2025-04-15', $this->item, $this->unit, $this->godown, $this->fiscalYear->id, 100, 10, $this->saleType, 'in');

    // May: +50 @12 in, -20 @10 out → closing 130.
    createPeriodicStockMovement('MAY-0001', '2025-05-05', $this->item, $this->unit, $this->godown, $this->fiscalYear->id, 50, 12, $this->saleType, 'in');
    createPeriodicStockMovement('MAY-0002', '2025-05-20', $this->item, $this->unit, $this->godown, $this->fiscalYear->id, 20, 10, $this->saleType, 'out');

    // June: +10 @12 in → opening 130, closing 140.
    createPeriodicStockMovement('JUN-0001', '2025-06-10', $this->item, $this->unit, $this->godown, $this->fiscalYear->id, 10, 12, $this->saleType, 'in');

    $result = $this->service->periodicStockReport([
        'period' => 'month',
        'from_date' => '2025-05-01',
        'to_date' => '2025-06-30',
    ]);

    expect($result['period'])->toBe('month');
    expect($result['from_date'])->toBe('2025-05-01');
    expect($result['to_date'])->toBe('2025-06-30');
    expect($result['periods'])->toHaveCount(2);

    $may = collect($result['rows'])->firstWhere('period_key', '2025-05');
    expect($may['opening_quantity'])->toBe(100.0);
    expect($may['inward_quantity'])->toBe(50.0);
    expect($may['outward_quantity'])->toBe(20.0);
    expect($may['closing_quantity'])->toBe(130.0);
    expect($may['opening_amount'])->toBe(1000.0);
    expect($may['closing_amount'])->toBe(1400.0);

    $june = collect($result['rows'])->firstWhere('period_key', '2025-06');
    expect($june['opening_quantity'])->toBe(130.0);
    expect($june['inward_quantity'])->toBe(10.0);
    expect($june['closing_quantity'])->toBe(140.0);

    expect($result['totals']['opening_quantity'])->toBe(100.0);
    expect($result['totals']['inward_quantity'])->toBe(60.0);
    expect($result['totals']['outward_quantity'])->toBe(20.0);
    expect($result['totals']['closing_quantity'])->toBe(140.0);
});

test('periodicStockReport() breaks movement into weekly buckets', function () {
    // Monday 2025-05-05 → Sunday 2025-05-11.
    createPeriodicStockMovement('WK1-0001', '2025-05-05', $this->item, $this->unit, $this->godown, $this->fiscalYear->id, 100, 10, $this->saleType, 'in');
    createPeriodicStockMovement('WK1-0002', '2025-05-11', $this->item, $this->unit, $this->godown, $this->fiscalYear->id, 20, 10, $this->saleType, 'out');

    // Week 2: +10 in.
    createPeriodicStockMovement('WK2-0001', '2025-05-12', $this->item, $this->unit, $this->godown, $this->fiscalYear->id, 10, 12, $this->saleType, 'in');

    $result = $this->service->periodicStockReport([
        'period' => 'week',
        'from_date' => '2025-05-05',
        'to_date' => '2025-05-18',
    ]);

    expect($result['period'])->toBe('week');
    expect($result['periods'])->toHaveCount(2);
    expect($result['periods'][0]['start_date'])->toBe('2025-05-05');
    expect($result['periods'][0]['end_date'])->toBe('2025-05-11');

    $weekOne = collect($result['rows'])->firstWhere('period_key', $result['periods'][0]['key']);
    expect($weekOne['opening_quantity'])->toBe(0.0);
    expect($weekOne['inward_quantity'])->toBe(100.0);
    expect($weekOne['outward_quantity'])->toBe(20.0);
    expect($weekOne['closing_quantity'])->toBe(80.0);

    $weekTwo = collect($result['rows'])->firstWhere('period_key', $result['periods'][1]['key']);
    expect($weekTwo['opening_quantity'])->toBe(80.0);
    expect($weekTwo['closing_quantity'])->toBe(90.0);
});

test('periodicStockReport() filters by stock item and godown', function () {
    $otherGodown = Godown::create(['name' => 'Store', 'code' => 'STORE']);

    createPeriodicStockMovement('A-0001', '2025-05-05', $this->item, $this->unit, $this->godown, $this->fiscalYear->id, 100, 10, $this->saleType, 'in');
    createPeriodicStockMovement('A-0002', '2025-05-06', $this->item, $this->unit, $otherGodown, $this->fiscalYear->id, 30, 10, $this->saleType, 'in');
    createPeriodicStockMovement('B-0001', '2025-05-07', $this->itemB, $this->unit, $this->godown, $this->fiscalYear->id, 5, 10, $this->saleType, 'in');

    $result = $this->service->periodicStockReport([
        'period' => 'month',
        'from_date' => '2025-05-01',
        'to_date' => '2025-05-31',
        'stock_item_id' => $this->item->id,
        'godown_id' => $this->godown->id,
    ]);

    expect($result['rows'])->toHaveCount(1);
    expect($result['rows'][0]['item_name'])->toBe('Item A');
    expect($result['rows'][0]['inward_quantity'])->toBe(100.0);
    expect($result['totals']['inward_quantity'])->toBe(100.0);
});

test('periodicStockReport() validates that from_date is not after to_date', function () {
    $this->service->periodicStockReport([
        'from_date' => '2025-06-30',
        'to_date' => '2025-05-01',
    ]);
})->throws(ValidationException::class);
