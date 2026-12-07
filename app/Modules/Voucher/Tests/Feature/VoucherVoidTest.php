<?php

namespace Modules\Voucher\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\ReceiptNoteReport\Services\ReceiptNoteReportService;
use Modules\User\Models\User;
use Modules\Voucher\Models\Voucher;
use Modules\Voucher\Services\VoucherVoidService;
use Modules\VoucherType\Models\VoucherType;
use Tests\TestCase;

/**
 * Standard posted-voucher void: the original voucher keeps its number, entries
 * and stock journal and is only flagged `void`. A linked Reversing Journal
 * (type 1009) is posted on the void date with every debit/credit swapped, and
 * a mirrored stock journal returns the goods at the original valuation.
 */
class VoucherVoidTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private VoucherType $deliveryNoteType;

    private int $fiscalYearId;

    private int $ledgerA;

    private int $ledgerB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::create([
            'name' => 'Void Tester',
            'email' => 'void-tester@example.com',
            'password' => 'password',
        ]);
        $this->actingAs($this->user);

        // The reversal posts through the normal voucher pipeline, so the user
        // needs an active reporting year (it covers the original date and today).
        $this->fiscalYearId = (int) DB::table('fiscal_years')->insertGetId([
            'company_id' => 1,
            'name' => 'FY 2026-27',
            'start_date' => '2026-04-01',
            'end_date' => '2027-03-31',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('user_fiscal_years')->insert([
            'user_id' => (string) $this->user->id,
            'fiscal_year_id' => (string) $this->fiscalYearId,
            'start_date' => '2026-04-01',
            'end_date' => '2027-03-31',
            'current_date' => now()->toDateString(),
        ]);

        $this->ledgerA = (int) DB::table('account_ledgers')->insertGetId([
            'name' => 'Sales Account',
            'code' => 'SALES',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->ledgerB = (int) DB::table('account_ledgers')->insertGetId([
            'name' => 'Sundry Debtors',
            'code' => 'DEBTORS',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->deliveryNoteType = VoucherType::create([
            'name' => 'Delivery Note',
            'code' => 'DLNT',
            'voucher_category_id' => 1,
            'status' => 'active',
        ]);

        // Seeded fixed id used by the void flow for the reversing document.
        VoucherType::create([
            'id' => 1009,
            'name' => 'Reversing Journal',
            'code' => 'RJRN',
            'voucher_category_id' => 1,
            'status' => 'active',
        ]);
    }

    private function makeVoucher(array $attributes = []): Voucher
    {
        return Voucher::create(array_merge([
            'voucher_no' => 'DLNT-'.uniqid(),
            'voucher_date' => '2026-05-17',
            'voucher_type_id' => $this->deliveryNoteType->id,
            'fiscal_year_id' => $this->fiscalYearId,
            'company_id' => 1,
            'status' => 'active',
        ], $attributes));
    }

    private function addEntries(Voucher $voucher, float $amount, ?int $ledgerA = null, ?int $ledgerB = null): void
    {
        $ledgerA ??= $this->ledgerA;
        $ledgerB ??= $this->ledgerB;

        DB::table('voucher_entries')->insert([
            [
                'voucher_id' => $voucher->id,
                'entry_order' => 1,
                'account_ledger_id' => $ledgerA,
                'debit' => 0,
                'credit' => $amount,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'voucher_id' => $voucher->id,
                'entry_order' => 2,
                'account_ledger_id' => $ledgerB,
                'debit' => $amount,
                'credit' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);
    }

    private function addStockJournal(Voucher $voucher): void
    {
        $journalId = DB::table('stock_journals')->insertGetId([
            'journal_no' => 'JRN-VOID-1',
            'journal_date' => '2026-05-17',
            'type' => 'out',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $entryId = DB::table('stock_journal_entries')->insertGetId([
            'stock_journal_id' => $journalId,
            'entry_order' => 1,
            'stock_item_id' => 1,
            'actual_quantity' => 5,
            'billing_quantity' => 5,
            // Valuation that must come back exactly, never re-costed.
            'item_cost' => 320.5,
            'rate' => 320.5,
            'amount' => 1602.5,
            'movement_type' => 'out',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $godownId = DB::table('stock_journal_godown_entries')->insertGetId([
            'stock_journal_entry_id' => $entryId,
            'entry_order' => 1,
            'godown_id' => 1,
            'batch_no' => 'BATCH-77',
            'actual_quantity' => 5,
            'billing_quantity' => 5,
            'rate' => 320.5,
            'amount' => 1602.5,
            'movement_type' => 'out',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // `amount` is a generated column (quantity × rate) on this table.
        DB::table('stock_journal_batch_entries')->insert([
            'stock_journal_entry_id' => $entryId,
            'stock_journal_godown_entry_id' => $godownId,
            'movement_type' => 'out',
            'batch_no' => 'BATCH-77',
            'serial_no' => 'SN-0001',
            'quantity' => 5,
            'rate' => 320.5,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $voucher->forceFill(['stock_journal_id' => $journalId])->save();
    }

    public function test_void_posts_a_reversing_journal_and_keeps_the_original_intact(): void
    {
        $voucher = $this->makeVoucher();
        $this->addEntries($voucher, 5910);

        $service = app(VoucherVoidService::class);
        $preview = $service->preview($voucher->id);

        $this->assertSame(5910.0, $preview['voucher']['amount']);
        $this->assertSame(5910.0, $preview['accounting']['totalDebit']);
        $this->assertTrue($preview['canVoid']);

        $voided = $service->void($voucher->id, ['reason' => 'Duplicate entry']);

        // Original: flagged void, number and entries untouched.
        $this->assertSame('void', $voided->status);
        $this->assertSame('Duplicate entry', $voided->void_reason);
        $this->assertSame($voucher->voucher_no, $voided->voucher_no);
        $this->assertSame(2, DB::table('voucher_entries')->where('voucher_id', $voucher->id)->count());

        // Reversal: own number, Reversing Journal type, linked to the original.
        $reversalId = $voided->reversal_voucher_id;
        $this->assertNotNull($reversalId);

        $reversal = Voucher::findOrFail($reversalId);
        $this->assertNotSame($voucher->voucher_no, $reversal->voucher_no);
        $this->assertSame(1009, (int) $reversal->voucher_type_id);
        $this->assertSame('reversal', $reversal->module);
        $this->assertSame($voucher->voucher_no, $reversal->reference_no);
        $this->assertSame('active', $reversal->status);

        $this->assertDatabaseHas('voucher_references', [
            'voucher_id' => $reversal->id,
            'ref_voucher_id' => $voucher->id,
            'type' => 'reversal',
        ]);

        // Every side is swapped: the reversal nets the original to zero.
        $originalEntries = DB::table('voucher_entries')->where('voucher_id', $voucher->id)->orderBy('entry_order')->get();
        $reversalEntries = DB::table('voucher_entries')->where('voucher_id', $reversal->id)->orderBy('entry_order')->get();

        $this->assertCount(2, $reversalEntries);
        foreach ($originalEntries as $index => $originalEntry) {
            $this->assertSame($originalEntry->account_ledger_id, $reversalEntries[$index]->account_ledger_id);
            $this->assertEquals((float) $originalEntry->debit, (float) $reversalEntries[$index]->credit);
            $this->assertEquals((float) $originalEntry->credit, (float) $reversalEntries[$index]->debit);
        }

        $this->assertSame(
            (float) DB::table('voucher_entries')->where('voucher_id', $voucher->id)->sum('debit'),
            (float) DB::table('voucher_entries')->where('voucher_id', $reversal->id)->sum('credit')
        );

        $this->assertSame($reversal->voucher_no, $voided->void_snapshot['reversalVoucherNo']);
        $this->assertSame('void', $voided->payment_status);
    }

    public function test_void_returns_stock_to_the_original_godown_batch_and_valuation(): void
    {
        $voucher = $this->makeVoucher();
        $this->addEntries($voucher, 1602.5);
        $this->addStockJournal($voucher);

        $voided = app(VoucherVoidService::class)->void($voucher->id, ['reason' => 'Wrong dispatch']);
        $reversal = Voucher::findOrFail($voided->reversal_voucher_id);

        // The original journal is untouched…
        $this->assertSame(1, DB::table('stock_journal_entries')
            ->where('stock_journal_id', $voucher->stock_journal_id)->count());

        // …and the reversal carries a mirrored journal returning the goods.
        $this->assertNotNull($reversal->stock_journal_id);
        $newEntry = DB::table('stock_journal_entries')
            ->where('stock_journal_id', $reversal->stock_journal_id)
            ->first();

        $this->assertSame('in', $newEntry->movement_type);
        $this->assertSame(1, (int) $newEntry->stock_item_id);
        $this->assertEquals(5, (float) $newEntry->actual_quantity);
        $this->assertEquals(320.5, (float) $newEntry->item_cost);
        $this->assertEquals(320.5, (float) $newEntry->rate);
        $this->assertEquals(1602.5, (float) $newEntry->amount);

        $newGodown = DB::table('stock_journal_godown_entries')
            ->where('stock_journal_entry_id', $newEntry->id)
            ->first();

        $this->assertSame('in', $newGodown->movement_type);
        $this->assertSame('BATCH-77', $newGodown->batch_no);
        $this->assertEquals(1, (int) $newGodown->godown_id);
        $this->assertEquals(5, (float) $newGodown->actual_quantity);

        $newBatch = DB::table('stock_journal_batch_entries')
            ->where('stock_journal_godown_entry_id', $newGodown->id)
            ->first();

        $this->assertSame('in', $newBatch->movement_type);
        $this->assertSame('SN-0001', $newBatch->serial_no);
        $this->assertEquals(5, (float) $newBatch->quantity);

        // Net stock movement of the pair is zero.
        $net = (float) DB::table('stock_journal_entries')
            ->whereIn('stock_journal_id', [$voucher->stock_journal_id, $reversal->stock_journal_id])
            ->sum(DB::raw("CASE WHEN movement_type = 'in' THEN actual_quantity ELSE -actual_quantity END"));
        $this->assertEquals(0, $net);
    }

    public function test_void_requires_a_reason(): void
    {
        $voucher = $this->makeVoucher();
        $this->addEntries($voucher, 100);

        $this->expectException(ValidationException::class);
        app(VoucherVoidService::class)->void($voucher->id, ['reason' => '  ']);
    }

    public function test_void_is_blocked_while_a_live_voucher_references_it(): void
    {
        $deliveryNote = $this->makeVoucher();
        $this->addEntries($deliveryNote, 5910);

        $freightBill = $this->makeVoucher([
            'voucher_no' => 'SLS-1',
            'module' => 'freight',
        ]);
        DB::table('voucher_references')->insert([
            'voucher_id' => $freightBill->id,
            'ref_voucher_id' => $deliveryNote->id,
            'type' => 'freight',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $service = app(VoucherVoidService::class);
        $preview = $service->preview($deliveryNote->id);

        $this->assertFalse($preview['canVoid']);
        $this->assertCount(1, $preview['blockers']);
        $this->assertSame('SLS-1', $preview['blockers'][0]['voucherNo']);

        $this->expectException(ValidationException::class);
        $service->void($deliveryNote->id, ['reason' => 'Should be blocked']);
    }

    public function test_cascade_voids_the_referencing_vouchers_with_their_own_reversals(): void
    {
        $deliveryNote = $this->makeVoucher();
        $this->addEntries($deliveryNote, 5910);

        $freightBill = $this->makeVoucher([
            'voucher_no' => 'SLS-2',
            'module' => 'freight',
        ]);
        $this->addEntries($freightBill, 4830);
        DB::table('voucher_references')->insert([
            'voucher_id' => $freightBill->id,
            'ref_voucher_id' => $deliveryNote->id,
            'type' => 'freight',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        app(VoucherVoidService::class)->void($deliveryNote->id, [
            'reason' => 'Whole cycle cancelled',
            'cascade' => true,
        ]);

        $this->assertSame('void', $deliveryNote->fresh()->status);
        $this->assertSame('void', $freightBill->fresh()->status);
        $this->assertNotNull($deliveryNote->fresh()->reversal_voucher_id);
        $this->assertNotNull($freightBill->fresh()->reversal_voucher_id);
        $this->assertSame(1009, (int) $deliveryNote->fresh()->reversal_voucher_id
            ? (int) Voucher::find($deliveryNote->fresh()->reversal_voucher_id)->voucher_type_id
            : 0);
    }

    public function test_voiding_an_already_voided_voucher_is_rejected(): void
    {
        $voucher = $this->makeVoucher(['status' => 'void']);

        $this->expectException(ValidationException::class);
        app(VoucherVoidService::class)->void($voucher->id, ['reason' => 'Again']);
    }

    public function test_type_scoped_reports_skip_voided_vouchers(): void
    {
        // A receipt note report is scoped to voucher type 2002, so the 1009
        // reversal never appears in it — the voided original has to be skipped
        // explicitly or its amount would keep inflating the totals.
        VoucherType::create([
            'id' => 2002,
            'name' => 'Receipt Note',
            'code' => 'RCNT',
            'voucher_category_id' => 1,
            'status' => 'active',
        ]);

        $voided = $this->makeVoucher(['voucher_type_id' => 2002, 'voucher_no' => 'RCPT-1']);
        $this->addEntries($voided, 1000);

        $live = $this->makeVoucher(['voucher_type_id' => 2002, 'voucher_no' => 'RCPT-2']);
        $this->addEntries($live, 2500);

        // The report sums both sides of each balanced voucher (2 × amount).
        $report = app(ReceiptNoteReportService::class);
        $this->assertEquals(7000, (float) $report->getGroupedByDate()->sum('total_amount'));

        app(VoucherVoidService::class)->void($voided->id, ['reason' => 'Wrong supplier copy']);

        $rows = $report->getGroupedByDate();
        $this->assertEquals(5000, (float) $rows->sum('total_amount'));
        $this->assertSame(1, (int) $rows->sum('voucher_count'));
    }

    public function test_voided_voucher_is_no_longer_a_blocker_for_its_parent(): void
    {
        $deliveryNote = $this->makeVoucher();
        $freightBill = $this->makeVoucher([
            'voucher_no' => 'SLS-3',
            'module' => 'freight',
            'status' => 'void',
        ]);
        DB::table('voucher_references')->insert([
            'voucher_id' => $freightBill->id,
            'ref_voucher_id' => $deliveryNote->id,
            'type' => 'freight',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $preview = app(VoucherVoidService::class)->preview($deliveryNote->id);

        $this->assertTrue($preview['canVoid']);
        $this->assertCount(0, $preview['blockers']);
        $this->assertCount(1, $preview['relatedVouchers']);
    }

    /**
     * Delete (void) is a role permission (VOUCHER_VOID): a user without the
     * grant cannot even read the preview, while Developer — a bypass role —
     * always can.
     */
    public function test_void_routes_require_the_voucher_void_permission(): void
    {
        $voucher = $this->makeVoucher();
        $this->addEntries($voucher, 100);

        $this->getJson('/api/vouchers/'.$voucher->id.'/void-preview')->assertForbidden();
        $this->postJson('/api/vouchers/'.$voucher->id.'/void', ['reason' => 'Wrong entry'])
            ->assertForbidden();

        $roleId = DB::table('roles')->insertGetId([
            'name' => 'Developer',
            'code' => 'DEVELOPER',
            'status' => 'active',
        ]);
        DB::table('user_roles')->insert([
            'user_id' => $this->user->id,
            'role_id' => $roleId,
        ]);

        $this->getJson('/api/vouchers/'.$voucher->id.'/void-preview')->assertOk();
    }
}
