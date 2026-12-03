<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Default prices for businesses on NguzoPay's provider accounts (D-044, 4 Dec 2026).
 * Platform rate cards, editable in Admin → Rate cards. A card that already exists for
 * the same provider is left alone. Own-account prices are not set here.
 */
return new class extends Migration
{
    private const CARDS = [
        ['provider' => 'snippe', 'fee_bps' => 300, 'fee_fixed' => 0, 'note' => 'Default: 3% per payment'],
        ['provider' => 'selcom', 'fee_bps' => 300, 'fee_fixed' => 0, 'note' => 'Default: 3% per payment'],
        ['provider' => 'azampay', 'fee_bps' => 150, 'fee_fixed' => 0, 'note' => 'Default: 1.5% per payment'],
        ['provider' => 'crdb', 'fee_bps' => 0, 'fee_fixed' => 3000, 'note' => 'Default: TZS 3,000 per payment'],
    ];

    public function up(): void
    {
        foreach (self::CARDS as $card) {
            $exists = DB::table('rate_cards')->whereNull('business_id')->whereNull('channel')
                ->where('provider', $card['provider'])->where('account', 'platform')->exists();
            if ($exists) {
                continue;
            }

            DB::table('rate_cards')->insert($card + [
                'id' => strtolower((string) Str::ulid()),
                'business_id' => null,
                'channel' => null,
                'account' => 'platform',
                'min_fee' => null,
                'max_fee' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        foreach (self::CARDS as $card) {
            DB::table('rate_cards')->whereNull('business_id')->whereNull('channel')->where('account', 'platform')
                ->where('provider', $card['provider'])->where('note', $card['note'])->delete();
        }
    }
};
