<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The 2026_08_10 migration that adds `vouchers.payment_mode` is recorded as
 * run in some databases while the column itself is missing (restored dumps /
 * drifted environments). Receipt saves then fail with
 * "Unknown column 'payment_mode' in 'INSERT INTO'". Re-add it when absent;
 * databases that already have the column are left untouched.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('vouchers', 'payment_mode')) {
            return;
        }

        Schema::table('vouchers', function (Blueprint $table) {
            $table->string('payment_mode', 255)->nullable()->after('remarks');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('vouchers', 'payment_mode')) {
            return;
        }

        Schema::table('vouchers', function (Blueprint $table) {
            $table->dropColumn('payment_mode');
        });
    }
};
