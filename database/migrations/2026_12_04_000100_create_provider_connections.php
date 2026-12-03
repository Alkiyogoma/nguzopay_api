<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per-business payment providers (D-043). Each business chooses, per provider, off,
 * NguzoPay's account, or its own account with its own keys (Snippe, Selcom, Azampay).
 * Payments on an own account never pass through NguzoPay: the fee they owe is billed monthly.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('provider_connections', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('business_id')->constrained()->cascadeOnDelete();
            $table->string('provider', 20);                     // snippe | selcom | azampay | crdb | nmb | mock
            $table->string('mode', 10)->default('platform');    // platform | own
            $table->boolean('enabled')->default(true);          // false = the business switched it off
            $table->text('credentials')->nullable();            // vault-encrypted JSON (own mode only)
            $table->string('webhook_token', 48)->nullable()->unique(); // own mode: /webhooks/{provider}/{token}
            $table->string('status', 20)->default('active');    // active | failed (last test failed)
            $table->string('test_message', 255)->nullable();
            $table->timestamp('tested_at')->nullable();
            $table->boolean('payouts_enabled')->default(false); // own mode: send payouts from the business's own balance
            $table->timestamp('blocked_at')->nullable();        // switched off by an NGUZO admin
            $table->string('blocked_reason', 255)->nullable();
            $table->foreignUlid('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['business_id', 'provider']);
        });

        Schema::table('payment_attempts', function (Blueprint $table) {
            $table->foreignUlid('provider_connection_id')->nullable()->after('provider')->constrained()->nullOnDelete();
        });
        Schema::table('inbound_events', function (Blueprint $table) {
            $table->foreignUlid('provider_connection_id')->nullable()->after('provider')->constrained()->nullOnDelete();
        });
        Schema::table('payments', function (Blueprint $table) {
            // true: the money went to the business's own provider account, not through NguzoPay.
            $table->boolean('own_account')->default(false)->after('provider');
        });
        Schema::table('payouts', function (Blueprint $table) {
            $table->foreignUlid('provider_connection_id')->nullable()->after('rail')->constrained()->nullOnDelete();
        });
        Schema::table('rate_cards', function (Blueprint $table) {
            $table->string('account', 10)->default('platform')->after('provider'); // platform | own
        });

        // Fees owed by businesses on their own accounts, billed monthly.
        Schema::create('fee_statements', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('business_id')->constrained()->cascadeOnDelete();
            $table->string('number', 30)->unique();
            $table->date('period_start');
            $table->date('period_end');
            $table->unsignedInteger('payments_count')->default(0);
            $table->unsignedBigInteger('payments_amount')->default(0);
            $table->unsignedBigInteger('payment_fees')->default(0);
            $table->unsignedInteger('payouts_count')->default(0);
            $table->unsignedBigInteger('payout_fees')->default(0);
            $table->unsignedBigInteger('total');
            $table->string('status', 20)->default('open');      // open | paid | waived
            $table->string('reference', 100)->nullable();       // how it was paid
            $table->timestamp('paid_at')->nullable();
            $table->foreignUlid('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['business_id', 'period_start']);
        });
        Schema::table('payments', function (Blueprint $table) {
            $table->foreignUlid('fee_statement_id')->nullable()->after('own_account')->constrained()->nullOnDelete();
        });
        Schema::table('payouts', function (Blueprint $table) {
            $table->foreignUlid('fee_statement_id')->nullable()->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('payouts', fn (Blueprint $t) => $t->dropConstrainedForeignId('fee_statement_id'));
        Schema::table('payments', fn (Blueprint $t) => $t->dropConstrainedForeignId('fee_statement_id'));
        Schema::dropIfExists('fee_statements');
        Schema::table('rate_cards', fn (Blueprint $t) => $t->dropColumn('account'));
        Schema::table('payouts', fn (Blueprint $t) => $t->dropConstrainedForeignId('provider_connection_id'));
        Schema::table('payments', fn (Blueprint $t) => $t->dropColumn('own_account'));
        Schema::table('inbound_events', fn (Blueprint $t) => $t->dropConstrainedForeignId('provider_connection_id'));
        Schema::table('payment_attempts', fn (Blueprint $t) => $t->dropConstrainedForeignId('provider_connection_id'));
        Schema::dropIfExists('provider_connections');
    }
};
