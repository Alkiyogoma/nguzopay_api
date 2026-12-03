<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Own-account billing (D-045, 4 Dec 2026): 0.5% per payment on a business's own provider
 * account (platform "own" rate card, editable in Admin → Rate cards); the monthly bill is
 * sent to the business and is due by the 3rd of the month it is issued in.
 */
return new class extends Migration
{
    private const NOTE = 'Default: 0.5% per payment on own accounts';

    public function up(): void
    {
        Schema::table('fee_statements', function (Blueprint $table) {
            $table->date('due_date')->nullable()->after('period_end');
            $table->timestamp('sent_at')->nullable()->after('status');
            $table->timestamp('reminded_at')->nullable()->after('sent_at');
            // The bill as an invoice from NGUZO's own business, payable online (mobile money, control number).
            $table->foreignUlid('invoice_id')->nullable()->after('total')->constrained()->nullOnDelete();
        });

        $exists = DB::table('rate_cards')->whereNull('business_id')->whereNull('channel')->whereNull('provider')->where('account', 'own')->exists();
        if (! $exists) {
            DB::table('rate_cards')->insert([
                'id' => strtolower((string) Str::ulid()),
                'business_id' => null,
                'channel' => null,
                'provider' => null,
                'account' => 'own',
                'fee_bps' => 50,
                'fee_fixed' => 0,
                'min_fee' => null,
                'max_fee' => null,
                'note' => self::NOTE,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('rate_cards')->where('account', 'own')->where('note', self::NOTE)->delete();
        Schema::table('fee_statements', function (Blueprint $t) {
            $t->dropConstrainedForeignId('invoice_id');
            $t->dropColumn(['due_date', 'sent_at', 'reminded_at']);
        });
    }
};
