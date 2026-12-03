<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the payout rail charged NguzoPay for a payout (Snippe takes its fee from
 * NguzoPay's Snippe balance, D-042). Booked as a payout cost when the payout completes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payouts', function (Blueprint $table) {
            $table->unsignedBigInteger('rail_fee')->nullable()->after('rail_sent_at');
        });
    }

    public function down(): void
    {
        Schema::table('payouts', function (Blueprint $table) {
            $table->dropColumn('rail_fee');
        });
    }
};
