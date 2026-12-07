<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Void (cancel) support for posted vouchers.
 *
 * The standard posted-voucher flow is used: the original voucher is never
 * deleted or edited — it is flagged `status = 'void'` and keeps its number,
 * entries and stock journal for the audit trail. Its effect is cancelled by a
 * linked Reversing Journal (voucher type 1009) that mirrors the entries with
 * debit and credit swapped and, when the original moved stock, carries a
 * mirrored stock journal returning the goods at their original valuation.
 *
 * `void_snapshot` records what the voucher affected at void time (accounting
 * lines, stock movements, references, the reversal voucher) so the day book
 * can show the cancelled document and the void dialog can explain it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vouchers', function (Blueprint $table) {
            $table->timestamp('voided_at')->nullable()->after('status');
            $table->unsignedBigInteger('voided_by')->nullable()->after('voided_at');
            $table->text('void_reason')->nullable()->after('voided_by');
            $table->json('void_snapshot')->nullable()->after('void_reason');
            // The Reversing Journal (1009) posted for this voucher, if any.
            $table->unsignedBigInteger('reversal_voucher_id')->nullable()->after('void_snapshot');

            $table->index(['status'], 'vouchers_status_index');
        });
    }

    public function down(): void
    {
        Schema::table('vouchers', function (Blueprint $table) {
            $table->dropIndex('vouchers_status_index');
            $table->dropColumn(['voided_at', 'voided_by', 'void_reason', 'void_snapshot', 'reversal_voucher_id']);
        });
    }
};
