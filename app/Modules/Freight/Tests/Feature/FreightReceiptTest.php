<?php

namespace Modules\Freight\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Modules\FiscalYear\Models\FiscalYear;
use Modules\Freight\Contracts\FreightServiceInterface;
use Modules\Godown\Models\Godown;
use Modules\ReceiptVoucher\Facades\ReceiptVoucherFacade;
use Modules\StockItem\Models\StockItem;
use Modules\StockJournal\Models\StockJournal;
use Modules\StockJournalEntry\Models\StockJournalEntry;
use Modules\StockJournalGodownEntry\Models\StockJournalGodownEntry;
use Modules\StockUnit\Models\StockUnit;
use Modules\User\Models\User;
use Modules\UserFiscalYear\Models\UserFiscalYear;
use Modules\Voucher\Models\Voucher;
use Modules\VoucherEntry\Models\VoucherEntry;
use Modules\VoucherReference\Models\VoucherReference;

beforeEach(function () {
    $this->user = User::create([
        'name' => 'Freight Receipt Test User',
        'email' => 'freight-receipt-test@example.com',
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

    UserFiscalYear::create([
        'user_id' => $this->user->id,
        'fiscal_year_id' => $this->fiscalYear->id,
        'start_date' => '2025-04-01',
        'end_date' => '2026-03-31',
    ]);

    foreach ([1003 => 'Receipt', 1006 => 'Sales', 2001 => 'Delivery Note'] as $id => $name) {
        DB::table('voucher_types')->insert([
            'id' => $id,
            'name' => $name,
            'code' => strtoupper(substr($name, 0, 4)),
            'voucher_category_id' => 1,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    $this->cashLedger = (int) DB::table('account_ledgers')->insertGetId([
        'name' => 'Cash Account',
        'code' => 'CASH',
        'status' => 'active',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this->partyLedger = (int) DB::table('account_ledgers')->insertGetId([
        'name' => 'Distributor A',
        'code' => 'DISTA',
        'ledgerable_type' => 'distributor',
        'status' => 'active',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $unit = StockUnit::create(['name' => 'Kilogram', 'code' => 'KG']);
    $godown = Godown::create(['name' => 'Godown A', 'code' => 'GA']);
    $item = StockItem::create([
        'name' => 'Item A',
        'code' => 'ITEMA',
        'stock_unit_id' => $unit->id,
    ]);

    // Delivery note (2001) with a stock journal — the Freight list only shows
    // delivery notes that carry stock.
    $this->deliveryNote = Voucher::create([
        'voucher_no' => 'DN-0001',
        'voucher_date' => '2025-06-15',
        'voucher_type_id' => 2001,
        'fiscal_year_id' => $this->fiscalYear->id,
        'company_id' => 1,
        'module' => 'delivery_note',
        'status' => 'active',
    ]);

    $journal = StockJournal::create([
        'journal_no' => 'DN-0001',
        'journal_date' => '2025-06-15',
        'type' => 'SALE',
        'remarks' => 'Delivery note movement',
    ]);
    $this->deliveryNote->update(['stock_journal_id' => $journal->id]);

    $entry = StockJournalEntry::create([
        'stock_journal_id' => $journal->id,
        'entry_order' => 1,
        'stock_item_id' => $item->id,
        'stock_unit_id' => $unit->id,
        'actual_quantity' => 10,
        'billing_quantity' => 10,
        'rate' => 10,
        'rate_unit_id' => $unit->id,
        'amount' => 100,
        'movement_type' => 'in',
    ]);

    StockJournalGodownEntry::create([
        'stock_journal_entry_id' => $entry->id,
        'entry_order' => 1,
        'godown_id' => $godown->id,
        'actual_quantity' => 10,
        'billing_quantity' => 10,
        'rate' => 10,
        'amount' => 100,
        'movement_type' => 'in',
    ]);

    // Freight bill (module = freight) for 500, linked to the delivery note.
    $this->freightBill = Voucher::create([
        'voucher_no' => 'FR-0001',
        'voucher_date' => '2025-06-20',
        'voucher_type_id' => 1006,
        'fiscal_year_id' => $this->fiscalYear->id,
        'company_id' => 1,
        'module' => 'freight',
        'status' => 'active',
    ]);

    VoucherReference::create([
        'voucher_id' => $this->freightBill->id,
        'ref_voucher_id' => $this->deliveryNote->id,
        'type' => 'freight',
    ]);

    foreach ([[1, 500, 0], [2, 0, 500]] as [$order, $debit, $credit]) {
        VoucherEntry::create([
            'voucher_id' => $this->freightBill->id,
            'entry_order' => $order,
            'account_ledger_id' => $order === 1 ? $this->partyLedger : $this->cashLedger,
            'debit' => $debit,
            'credit' => $credit,
        ]);
    }
});

test('delivery note list exposes the freight bill and its settled amount', function () {
    // A 200 receipt already linked to the bill (type freight_payment).
    $receipt = Voucher::create([
        'voucher_no' => 'RCPT-0001',
        'voucher_date' => '2025-06-21',
        'voucher_type_id' => 1003,
        'fiscal_year_id' => $this->fiscalYear->id,
        'company_id' => 1,
        'module' => 'receipt_voucher',
        'status' => 'active',
    ]);

    VoucherReference::create([
        'voucher_id' => $receipt->id,
        'ref_voucher_id' => $this->freightBill->id,
        'type' => 'freight_payment',
    ]);

    foreach ([[1, 200, 0], [2, 0, 200]] as [$order, $debit, $credit]) {
        VoucherEntry::create([
            'voucher_id' => $receipt->id,
            'entry_order' => $order,
            'account_ledger_id' => $order === 1 ? $this->cashLedger : $this->partyLedger,
            'debit' => $debit,
            'credit' => $credit,
        ]);
    }

    $result = app(FreightServiceInterface::class)->getDeliveryNote(1, 10, [
        'freight_status' => 'all',
    ]);

    expect($result)->toHaveCount(1);

    $row = $result->first();
    expect($row->freight_voucher_id)->toBe($this->freightBill->id)
        ->and($row->freight_voucher_no)->toBe('FR-0001')
        ->and((float) $row->freight_bill_amount)->toBe(500.0)
        ->and((float) $row->freight_paid_amount)->toBe(200.0)
        ->and($row->freight_payment_status)->toBe('partially_paid');

    // The Freight screen reads the camelCase keys off the serialized row.
    $response = $this->getJson('/api/freights/delivery_note?freight_status=all')->assertOk();

    expect($response->json('data.0.freightVoucherId'))->toBe($this->freightBill->id)
        ->and($response->json('data.0.freightVoucherNo'))->toBe('FR-0001')
        ->and((float) $response->json('data.0.freightBillAmount'))->toBe(500.0)
        ->and((float) $response->json('data.0.freightPaidAmount'))->toBe(200.0)
        ->and($response->json('data.0.freightPaymentStatus'))->toBe('partially_paid');
});

test('an existing freight receipt can be edited without changing its number', function () {
    $payload = [
        'freight_id' => $this->freightBill->id,
        'payment_mode' => 'cash',
        'amount' => 200,
        'receipt_date' => '2025-06-21',
        'party_ledger_id' => $this->partyLedger,
        'transaction_ledger_id' => $this->cashLedger,
        'remarks' => 'First entry',
    ];

    $receipt = ReceiptVoucherFacade::storeFreightReceiptVoucher($payload);
    $originalNo = $receipt->voucher_no;
    $originalEntryIds = VoucherEntry::where('voucher_id', $receipt->id)
        ->orderBy('entry_order')
        ->pluck('id')
        ->all();

    $updated = ReceiptVoucherFacade::updateFreightReceiptVoucher(
        array_merge($payload, [
            'amount' => 350,
            'payment_mode' => 'cheque',
            'remarks' => 'Corrected amount',
        ]),
        $receipt->id,
    );

    expect($updated->voucher_no)->toBe($originalNo)
        ->and($updated->payment_mode)->toBe('cheque')
        ->and($updated->remarks)->toBe('Corrected amount')
        ->and(VoucherEntry::where('voucher_id', $receipt->id)->count())->toBe(2)
        ->and((float) VoucherEntry::where('voucher_id', $receipt->id)->sum('debit'))->toBe(350.0)
        ->and((float) VoucherEntry::where('voucher_id', $receipt->id)->sum('credit'))->toBe(350.0)
        // Entries are updated in place, not appended.
        ->and(VoucherEntry::where('voucher_id', $receipt->id)->orderBy('entry_order')->pluck('id')->all())
        ->toBe($originalEntryIds)
        ->and(VoucherReference::where('voucher_id', $receipt->id)->where('type', 'freight_payment')->count())->toBe(1);

    // While editing, the receipt's own amount is excluded from the paid total:
    // 350 is the only receipt, so the full 500 bill still accepts 500.
    $updated = ReceiptVoucherFacade::updateFreightReceiptVoucher(
        array_merge($payload, ['amount' => 500]),
        $receipt->id,
    );

    expect((float) VoucherEntry::where('voucher_id', $receipt->id)->sum('debit'))->toBe(500.0);

    // ...but a receipt can never exceed the bill's face value, even when it is
    // the only receipt on the bill.
    $error = null;
    try {
        ReceiptVoucherFacade::updateFreightReceiptVoucher(
            array_merge($payload, ['amount' => 550]),
            $receipt->id,
        );
    } catch (\Exception $e) {
        $error = $e->getMessage();
    }

    expect($error)->toContain('exceeds the outstanding freight bill balance of 500.00');
});

test('freight receipt cannot exceed the outstanding freight bill balance', function () {
    $payload = [
        'freight_id' => $this->freightBill->id,
        'payment_mode' => 'cash',
        'amount' => 600,
        'receipt_date' => '2025-06-21',
        'party_ledger_id' => $this->partyLedger,
        'transaction_ledger_id' => $this->cashLedger,
        'remarks' => 'Overpayment attempt',
    ];

    $error = null;
    try {
        ReceiptVoucherFacade::storeFreightReceiptVoucher($payload);
    } catch (\Exception $e) {
        $error = $e->getMessage();
    }

    expect($error)->toContain('exceeds the outstanding freight bill balance of 500.00')
        ->and(Voucher::where('module', 'receipt_voucher')->count())->toBe(0);

    // A partial receipt within the balance is stored and linked to the bill.
    $receipt = ReceiptVoucherFacade::storeFreightReceiptVoucher(
        array_merge($payload, ['amount' => 300])
    );

    $this->assertDatabaseHas('vouchers', [
        'id' => $receipt->id,
        'voucher_type_id' => 1003,
        'module' => 'receipt_voucher',
    ]);
    $this->assertDatabaseHas('voucher_references', [
        'voucher_id' => $receipt->id,
        'ref_voucher_id' => $this->freightBill->id,
        'type' => 'freight_payment',
    ]);

    // Balance is now 200 — another 300 must be refused.
    $error = null;
    try {
        ReceiptVoucherFacade::storeFreightReceiptVoucher(
            array_merge($payload, ['amount' => 300])
        );
    } catch (\Exception $e) {
        $error = $e->getMessage();
    }

    expect($error)->toContain('exceeds the outstanding freight bill balance of 200.00');
});
