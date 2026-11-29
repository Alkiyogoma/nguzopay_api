<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bank checkout (Azampay, D-032): the payer's bank and a masked account number.
 * The one-time code the payer gives is never stored anywhere.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_intents', function (Blueprint $table) {
            $table->string('bank', 10)->nullable()->after('operator');            // crdb | nmb
            $table->string('payer_account', 40)->nullable()->after('payer_phone'); // masked, e.g. ••••••••4521
        });
    }

    public function down(): void
    {
        Schema::table('payment_intents', fn (Blueprint $table) => $table->dropColumn(['bank', 'payer_account']));
    }
};
