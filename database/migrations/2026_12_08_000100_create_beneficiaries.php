<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P3-1 (D-050): saved recipients a business pays (staff, suppliers), in groups,
 * with the name the provider has on the account. Payouts remember which one they paid.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('beneficiary_groups', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('business_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            $table->string('description', 255)->nullable();
            $table->timestamps();
            $table->unique(['business_id', 'name']);
        });

        Schema::create('beneficiaries', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('business_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('group_id')->nullable()->constrained('beneficiary_groups')->nullOnDelete();
            $table->string('reference', 40)->nullable();                  // staff number, supplier code
            $table->string('name', 150);                                  // as the business knows them
            $table->string('channel', 20);                                // mobile_money | bank
            $table->string('operator', 20)->nullable();
            $table->string('bank_code', 20)->nullable();                  // TanzanianBanks key
            $table->string('account_number', 40);                         // 255XXXXXXXXX for wallets
            $table->string('destination', 80);                            // mm:2557… | bank:CRDB:015…, one per business
            $table->string('phone', 20)->nullable();                      // to tell them they were paid
            $table->unsignedBigInteger('default_amount')->nullable();     // e.g. monthly salary, used by batches (P3-2)
            $table->string('notes', 255)->nullable();

            $table->string('name_check', 20)->default('unchecked');       // unchecked | matched | mismatch | not_found | unavailable
            $table->string('registered_name', 150)->nullable();           // what the provider returned
            $table->string('name_check_message', 255)->nullable();
            $table->timestamp('name_checked_at')->nullable();

            $table->timestamp('archived_at')->nullable();
            $table->foreignUlid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUlid('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['business_id', 'destination']);
            $table->index(['business_id', 'archived_at']);
            $table->index(['business_id', 'name_check']);
        });

        Schema::table('payouts', function (Blueprint $table) {
            $table->foreignUlid('beneficiary_id')->nullable()->after('business_id')->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('payouts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('beneficiary_id');
        });
        Schema::dropIfExists('beneficiaries');
        Schema::dropIfExists('beneficiary_groups');
    }
};
