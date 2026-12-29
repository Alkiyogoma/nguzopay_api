<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Support tickets the merchant opens from the portal. One short back-and-forth table so the
 * sender can see its state ("sent", "answered") and NGUZO can list and answer them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('support_tickets', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('number', 20)->unique();            // "SUP-yymmdd-XXXX"
            $table->foreignUlid('business_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUlid('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('category', 20);                    // account | payments | payouts | kyc | billing | api | other
            $table->string('subject', 150);
            $table->text('message');
            $table->string('reply_email', 150);                // may differ from the user's own email
            $table->string('reply_phone', 20)->nullable();
            $table->string('status', 10)->default('open');     // open | answered | closed
            $table->string('priority', 10)->default('normal'); // normal | high (merchant-set)
            $table->foreignUlid('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $table->text('reply')->nullable();
            $table->timestamp('answered_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();

            $table->index(['business_id', 'status']);
            $table->index(['user_id', 'created_at']);
            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('support_tickets');
    }
};
