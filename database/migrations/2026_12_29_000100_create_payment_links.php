<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Hosted checkout links a merchant shares (QR, Instagram bio, invoice email).
 * The payer opens /l/{slug}, enters amount (when open) and phone/email, and an
 * invoice is created on the fly from the link's template. From there the normal
 * invoice public flow pays it (mobile money, bank checkout, control number).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_links', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('business_id')->constrained()->cascadeOnDelete();
            $table->string('slug', 20)->unique();                     // part of the public URL, 10–20 chars
            $table->string('name', 80);                                // merchant-facing label
            $table->string('title', 120);                              // shown on the public page
            $table->string('description', 500)->nullable();            // body shown on the public page
            $table->string('mode', 10);                                // fixed | open | donation
            $table->unsignedBigInteger('amount')->nullable();          // fixed; also the suggested amount for donation
            $table->unsignedBigInteger('min_amount')->nullable();      // open/donation
            $table->unsignedBigInteger('max_amount')->nullable();      // open/donation
            $table->string('currency', 3)->default('TZS');
            $table->boolean('collect_name')->default(true);
            $table->boolean('collect_email')->default(false);
            $table->boolean('collect_phone')->default(true);           // required for mobile money
            $table->string('reference_label', 60)->nullable();         // e.g. "Order number", "Student ID"
            $table->boolean('reference_required')->default(false);
            $table->string('success_message', 500)->nullable();
            $table->string('success_url', 500)->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->unsignedInteger('max_uses')->nullable();
            $table->unsignedInteger('uses_count')->default(0);
            $table->unsignedBigInteger('paid_amount_total')->default(0);
            $table->string('status', 10)->default('active');           // active | paused | archived
            $table->foreignUlid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['business_id', 'status']);
        });

        Schema::table('invoices', function (Blueprint $table) {
            $table->foreignUlid('payment_link_id')->nullable()->after('batch_id')->constrained('payment_links')->nullOnDelete();
            $table->index('payment_link_id');
        });
    }

    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->dropForeign(['payment_link_id']);
            $table->dropIndex(['payment_link_id']);
            $table->dropColumn('payment_link_id');
        });
        Schema::dropIfExists('payment_links');
    }
};
