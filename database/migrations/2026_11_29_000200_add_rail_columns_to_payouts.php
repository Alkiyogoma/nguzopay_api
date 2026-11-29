<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Payouts sent through a payout rail (Azampay disbursement, D-033) instead of by hand.
 * The payout reference is the externalReferenceId sent to Azampay (≤30 characters).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payouts', function (Blueprint $table) {
            $table->string('rail', 20)->nullable()->after('status');                  // null = paid by hand | azampay
            $table->string('provider_reference', 128)->nullable()->after('rail');     // Azampay pgReferenceId
            $table->string('rail_state', 20)->nullable()->after('provider_reference'); // sent | ambiguous | duplicate
            $table->string('rail_message', 255)->nullable()->after('rail_state');
            $table->timestamp('rail_sent_at')->nullable()->after('rail_message');
            $table->json('name_check')->nullable()->after('rail_sent_at');           // registered name from the lookup

            $table->index(['rail', 'status']);
        });
    }

    public function down(): void
    {
        Schema::table('payouts', function (Blueprint $table) {
            $table->dropIndex(['rail', 'status']);
            $table->dropColumn(['rail', 'provider_reference', 'rail_state', 'rail_message', 'rail_sent_at', 'name_check']);
        });
    }
};
