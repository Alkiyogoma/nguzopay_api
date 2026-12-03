<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P1 completion (D-038…D-041): outbound webhooks, signed merchant API requests,
 * merchant API request logs, SMS receipts/invoices log, and rate cards.
 */
return new class extends Migration
{
    public function up(): void
    {
        // ── Outbound webhooks (D-038) ───────────────────────────────────
        Schema::create('webhook_endpoints', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('business_id')->constrained()->cascadeOnDelete();
            $table->string('url', 500);
            $table->string('description', 120)->nullable();
            $table->json('events');                               // ["*"] or a list of event types
            $table->text('secret');                               // vault-encrypted whsec_…
            $table->boolean('enabled')->default(true);
            $table->string('disabled_reason', 255)->nullable();
            $table->unsignedInteger('consecutive_failures')->default(0);
            $table->timestamp('last_success_at')->nullable();
            $table->timestamp('last_failure_at')->nullable();
            $table->foreignUlid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['business_id', 'enabled']);
        });

        Schema::create('webhook_events', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('business_id')->constrained()->cascadeOnDelete();
            $table->string('type', 60);
            $table->json('payload');
            $table->timestamp('created_at')->useCurrent();

            $table->index(['business_id', 'created_at']);
        });

        Schema::create('webhook_deliveries', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('webhook_event_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('webhook_endpoint_id')->constrained()->cascadeOnDelete();
            $table->string('status', 12)->default('pending');     // pending | succeeded | failed
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('next_attempt_at')->nullable();
            $table->unsignedSmallInteger('last_status_code')->nullable();
            $table->string('last_error', 255)->nullable();
            $table->string('response_excerpt', 500)->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamps();

            $table->unique(['webhook_event_id', 'webhook_endpoint_id']);
            $table->index(['status', 'next_attempt_at']);
            $table->index(['webhook_endpoint_id', 'created_at']);
        });

        // ── Signed merchant API requests (D-039) ────────────────────────
        Schema::table('api_keys', function (Blueprint $table) {
            $table->text('signing_secret')->nullable()->after('token_hash'); // vault-encrypted np_sig_…
            $table->boolean('require_signature')->default(false)->after('signing_secret');
        });

        Schema::create('api_request_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('business_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignUlid('api_key_id')->nullable()->constrained()->nullOnDelete();
            $table->string('request_id', 40);
            $table->string('method', 8);
            $table->string('path', 255);
            $table->unsignedSmallInteger('status');
            $table->string('error_code', 40)->nullable();
            $table->boolean('signed')->default(false);
            $table->unsignedInteger('duration_ms');
            $table->string('ip', 45)->nullable();
            $table->string('idempotency_key', 64)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['business_id', 'created_at']);
        });

        // ── SMS receipts and invoices (D-040) ───────────────────────────
        Schema::create('sms_messages', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('business_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('purpose', 20);                        // receipt | invoice | reminder | test
            $table->nullableUlidMorphs('subject');
            $table->string('sender_id', 11);
            $table->string('to', 15);
            $table->text('body');
            $table->unsignedSmallInteger('segments')->default(1);
            $table->string('status', 10)->default('queued');      // queued | sent | failed
            $table->string('error', 255)->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            $table->index(['business_id', 'created_at']);
        });

        Schema::table('businesses', function (Blueprint $table) {
            $table->boolean('sms_receipts')->default(true)->after('fee_fixed');
            $table->boolean('sms_invoices')->default(false)->after('sms_receipts');
            $table->string('sms_language', 2)->default('sw')->after('sms_invoices'); // sw | en
        });

        // ── Rate cards (D-041) ──────────────────────────────────────────
        Schema::create('rate_cards', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('business_id')->nullable()->constrained()->cascadeOnDelete(); // null = platform card
            $table->string('channel', 20)->nullable();            // mobile_money | bank | null = any
            $table->string('provider', 20)->nullable();           // snippe | azampay | crdb | … | null = any
            $table->unsignedInteger('fee_bps')->default(0);
            $table->unsignedBigInteger('fee_fixed')->default(0);
            $table->unsignedBigInteger('min_fee')->nullable();
            $table->unsignedBigInteger('max_fee')->nullable();
            $table->string('note', 255)->nullable();
            $table->foreignUlid('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['business_id', 'channel', 'provider']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rate_cards');
        Schema::table('businesses', fn (Blueprint $t) => $t->dropColumn(['sms_receipts', 'sms_invoices', 'sms_language']));
        Schema::dropIfExists('sms_messages');
        Schema::dropIfExists('api_request_logs');
        Schema::table('api_keys', fn (Blueprint $t) => $t->dropColumn(['signing_secret', 'require_signature']));
        Schema::dropIfExists('webhook_deliveries');
        Schema::dropIfExists('webhook_events');
        Schema::dropIfExists('webhook_endpoints');
    }
};
