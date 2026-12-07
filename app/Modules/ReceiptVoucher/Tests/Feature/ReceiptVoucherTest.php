<?php

namespace Modules\ReceiptVoucher\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\User\Models\User;
use Modules\Voucher\Models\Voucher;
use Tests\TestCase;

/**
 * `/receipt_vouchers` is the shared endpoint behind every hand-entered voucher
 * screen (receipt, payment, journal, contra, reversing journal, …). It must
 * read and write the `vouchers` table for any voucher type, and accept the
 * camelCase payload those screens send.
 */
class ReceiptVoucherTest extends TestCase
{
    use RefreshDatabase;

    private int $fiscalYearId;

    private int $ledgerA;

    private int $ledgerB;

    protected function setUp(): void
    {
        parent::setUp();

        $user = User::create([
            'name' => 'Voucher Tester',
            'email' => 'voucher-tester@example.com',
            'password' => 'password',
        ]);
        $this->actingAs($user);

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
            'user_id' => (string) $user->id,
            'fiscal_year_id' => (string) $this->fiscalYearId,
            'start_date' => '2026-04-01',
            'end_date' => '2027-03-31',
            'current_date' => now()->toDateString(),
        ]);

        $this->ledgerA = (int) DB::table('account_ledgers')->insertGetId([
            'name' => 'Cash Account',
            'code' => 'CASH',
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

        // Seeded fixed ids the voucher rules validate against.
        foreach ([1003 => 'Receipt', 1009 => 'Reversing Journal'] as $id => $name) {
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
    }

    private function makeVoucher(int $voucherTypeId, string $voucherNo): Voucher
    {
        $voucher = Voucher::create([
            'voucher_no' => $voucherNo,
            'voucher_date' => '2026-05-17',
            'voucher_type_id' => $voucherTypeId,
            'fiscal_year_id' => $this->fiscalYearId,
            'company_id' => 1,
            'status' => 'active',
        ]);

        DB::table('voucher_entries')->insert([
            [
                'voucher_id' => $voucher->id,
                'entry_order' => 1,
                'account_ledger_id' => $this->ledgerA,
                'debit' => 0,
                'credit' => 500,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'voucher_id' => $voucher->id,
                'entry_order' => 2,
                'account_ledger_id' => $this->ledgerB,
                'debit' => 500,
                'credit' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        return $voucher;
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'voucherDate' => '2026-05-20',
            'voucherTypeId' => 1009,
            'module' => 'journal',
            'remarks' => 'Reversing journal entry',
            'voucherEntries' => [
                [
                    'entryOrder' => 1,
                    'accountLedgerId' => $this->ledgerA,
                    'debit' => 0,
                    'credit' => 750,
                ],
                [
                    'entryOrder' => 2,
                    'accountLedgerId' => $this->ledgerB,
                    'debit' => 750,
                    'credit' => 0,
                ],
            ],
        ], $overrides);
    }

    public function test_index_lists_every_voucher_type_of_the_reporting_year(): void
    {
        $reversal = $this->makeVoucher(1009, 'RVJL-TEST-1');
        $receipt = $this->makeVoucher(1003, 'RCPT-TEST-1');

        $response = $this->getJson('/api/receipt_vouchers');

        $response->assertOk();
        $ids = collect($response->json('data'))->pluck('id')->all();
        $this->assertContains($reversal->id, $ids);
        $this->assertContains($receipt->id, $ids);
    }

    public function test_index_filters_by_voucher_type(): void
    {
        $reversal = $this->makeVoucher(1009, 'RVJL-TEST-5');
        $receipt = $this->makeVoucher(1003, 'RCPT-TEST-3');

        $single = $this->getJson('/api/receipt_vouchers?voucher_type_id=1009');
        $single->assertOk();
        $this->assertSame([$reversal->id], collect($single->json('data'))->pluck('id')->all());

        // A comma-separated list is accepted too.
        $multiple = $this->getJson('/api/receipt_vouchers?voucher_type_id=1009,1003');
        $multiple->assertOk();
        $this->assertSame(
            collect([$reversal->id, $receipt->id])->sort()->values()->all(),
            collect($multiple->json('data'))->pluck('id')->sort()->values()->all()
        );
    }

    public function test_show_returns_the_voucher_for_the_edit_screens(): void
    {
        $voucher = $this->makeVoucher(1009, 'RVJL-TEST-2');

        $response = $this->getJson('/api/receipt_vouchers/'.$voucher->id);

        $response->assertOk()
            ->assertJsonPath('data.id', $voucher->id)
            ->assertJsonPath('data.voucherNo', 'RVJL-TEST-2')
            ->assertJsonPath('data.voucherTypeId', 1009)
            ->assertJsonCount(2, 'data.voucherEntries');
    }

    public function test_show_returns_vouchers_of_any_type_not_just_receipts(): void
    {
        $receipt = $this->makeVoucher(1003, 'RCPT-TEST-2');

        $this->getJson('/api/receipt_vouchers/'.$receipt->id)
            ->assertOk()
            ->assertJsonPath('data.voucherTypeId', 1003);
    }

    public function test_store_creates_the_voucher_from_a_camel_case_payload(): void
    {
        $response = $this->postJson('/api/receipt_vouchers', $this->payload());

        $response->assertCreated()
            ->assertJsonPath('data.voucherTypeId', 1009)
            ->assertJsonPath('data.remarks', 'Reversing journal entry');

        $voucherId = $response->json('data.id');
        $this->assertDatabaseHas('vouchers', [
            'id' => $voucherId,
            'voucher_type_id' => 1009,
            'fiscal_year_id' => $this->fiscalYearId,
        ]);
        $this->assertSame(2, DB::table('voucher_entries')->where('voucher_id', $voucherId)->count());
        $this->assertEquals(750, (float) DB::table('voucher_entries')
            ->where('voucher_id', $voucherId)->sum('debit'));
    }

    public function test_update_changes_the_voucher(): void
    {
        $voucher = $this->makeVoucher(1009, 'RVJL-TEST-3');

        $response = $this->putJson('/api/receipt_vouchers/'.$voucher->id, $this->payload([
            'id' => $voucher->id,
            'remarks' => 'Amended reversal',
        ]));

        $response->assertOk();
        $this->assertDatabaseHas('vouchers', [
            'id' => $voucher->id,
            'remarks' => 'Amended reversal',
        ]);
    }

    public function test_destroy_deletes_the_voucher(): void
    {
        $voucher = $this->makeVoucher(1009, 'RVJL-TEST-4');

        $this->deleteJson('/api/receipt_vouchers/'.$voucher->id)->assertOk();

        $this->assertDatabaseMissing('vouchers', ['id' => $voucher->id]);
    }
}
