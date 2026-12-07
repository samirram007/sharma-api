<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Adds the sender-side freight rate/charges to the dispatch details.
 *
 * The columns were briefly shipped by an earlier build on some databases, so
 * the migration checks for each column before adding it: a database that
 * already has one of them can still finish `php artisan migrate` instead of
 * failing with "Duplicate column name".
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('voucher_dispatch_details')) {
            return;
        }

        Schema::table('voucher_dispatch_details', function (Blueprint $table) {
            if (! Schema::hasColumn('voucher_dispatch_details', 'sender_rate')) {
                $table->decimal('sender_rate', 15, 2)->nullable()->after('rate');
            }

            if (! Schema::hasColumn('voucher_dispatch_details', 'sender_freight_charges')) {
                $table->decimal('sender_freight_charges', 15, 2)->nullable()->after('freight_charges');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('voucher_dispatch_details')) {
            return;
        }

        $columns = array_values(array_filter(
            ['sender_rate', 'sender_freight_charges'],
            fn (string $column) => Schema::hasColumn('voucher_dispatch_details', $column)
        ));

        if ($columns === []) {
            return;
        }

        Schema::table('voucher_dispatch_details', function (Blueprint $table) use ($columns) {
            $table->dropColumn($columns);
        });
    }
};
