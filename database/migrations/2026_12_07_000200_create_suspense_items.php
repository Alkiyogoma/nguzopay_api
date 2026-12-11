<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P2-1 (D-049): the suspense queue. Money (or a provider event about money) that NguzoPay
 * could not match is held here until NGUZO assigns, refunds, writes off or dismisses it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('suspense_items', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('reference', 20)->unique();                  // SUS-261207-AB12
            $table->string('kind', 30);                                   // unmatched_payment | reversal | currency | payout_unmatched | manual
            $table->string('provider', 20);
            $table->foreignId('inbound_event_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUlid('provider_connection_id')->nullable()->constrained()->nullOnDelete();
            $table->boolean('own_account')->default(false);
            $table->foreignUlid('business_id')->nullable()->constrained()->nullOnDelete();   // when known
            $table->foreignUlid('payment_id')->nullable()->constrained()->nullOnDelete();    // the reversed payment, or the payment created on assign
            $table->unsignedBigInteger('amount')->nullable();
            $table->string('currency', 3)->default('TZS');
            $table->boolean('holds_money')->default(false);               // posted to the suspense ledger account
            $table->string('provider_reference', 120)->nullable();
            $table->string('payer_phone', 20)->nullable();
            $table->string('payer_name', 120)->nullable();
            $table->string('summary', 255);
            $table->timestamp('received_at');

            $table->string('status', 20)->default('open');                // open | pending_approval | refund_approved | resolved
            $table->json('proposal')->nullable();                         // {action, business_id, invoice_id, refund_phone, note}
            $table->foreignUlid('proposed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('proposed_at')->nullable();
            $table->foreignUlid('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();

            $table->string('resolution', 20)->nullable();                 // assigned | refunded | written_off | dismissed
            $table->string('resolution_note', 255)->nullable();
            $table->string('resolution_reference', 120)->nullable();      // refund transfer reference
            $table->foreignUlid('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'received_at']);
            $table->index('provider_reference');
            $table->unique(['inbound_event_id', 'kind']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('suspense_items');
    }
};
