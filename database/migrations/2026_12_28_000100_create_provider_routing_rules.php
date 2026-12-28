<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Admin-managed routing: pick the underlying provider per request from
 * operator, amount band and channel. First matching enabled rule wins,
 * sorted by priority (higher first); no match → the business's own default.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('provider_routing_rules', function (Blueprint $t) {
            $t->ulid('id')->primary();
            // null business_id = platform-wide rule; set = scoped to that business.
            $t->foreignUlid('business_id')->nullable()->constrained('businesses')->cascadeOnDelete();
            // Match conditions — null means "any".
            $t->string('channel', 24)->nullable();             // mobile_money | bank | null
            $t->string('operator', 24)->nullable();            // mpesa | airtel | tigo | halopesa | azampesa | orange | afrimoney
            $t->unsignedBigInteger('min_amount')->nullable();  // inclusive, TZS
            $t->unsignedBigInteger('max_amount')->nullable();  // inclusive, TZS
            // Outcome.
            $t->string('provider', 32);                        // one of ProviderRegistry::MAP
            $t->integer('priority')->default(100);             // higher runs first
            $t->boolean('enabled')->default(true);
            $t->string('note', 255)->nullable();
            $t->foreignUlid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();

            $t->index(['enabled', 'priority']);
            $t->index(['business_id', 'enabled', 'priority']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('provider_routing_rules');
    }
};
