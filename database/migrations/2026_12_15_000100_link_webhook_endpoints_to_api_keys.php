<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tie each webhook endpoint to one API key (1:1) with its callback URL, instead of to the business
 * directly. Existing endpoints migrate to the business's oldest API key; orphans are dropped.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('webhook_endpoints', function (Blueprint $table) {
            $table->foreignUlid('api_key_id')->nullable()->after('id')->constrained()->cascadeOnDelete();
        });

        // Backfill: attach each endpoint to the business's oldest API key.
        $rows = DB::table('webhook_endpoints')->select('id', 'business_id')->get();
        foreach ($rows as $row) {
            $keyId = DB::table('api_keys')->where('business_id', $row->business_id)->orderBy('created_at')->value('id');
            if ($keyId) {
                DB::table('webhook_endpoints')->where('id', $row->id)->update(['api_key_id' => $keyId]);
            }
        }
        DB::table('webhook_endpoints')->whereNull('api_key_id')->delete();

        Schema::table('webhook_endpoints', function (Blueprint $table) {
            $table->dropForeign(['business_id']);
            $table->dropIndex(['business_id', 'enabled']);
            $table->dropColumn('business_id');
        });

        Schema::table('webhook_endpoints', function (Blueprint $table) {
            $table->string('api_key_id', 26)->nullable(false)->change();
            $table->unique('api_key_id');
            $table->index('enabled');
        });
    }

    public function down(): void
    {
        Schema::table('webhook_endpoints', function (Blueprint $table) {
            $table->foreignUlid('business_id')->nullable()->after('id')->constrained()->cascadeOnDelete();
        });
        $rows = DB::table('webhook_endpoints')->select('id', 'api_key_id')->get();
        foreach ($rows as $row) {
            $businessId = DB::table('api_keys')->where('id', $row->api_key_id)->value('business_id');
            DB::table('webhook_endpoints')->where('id', $row->id)->update(['business_id' => $businessId]);
        }
        Schema::table('webhook_endpoints', function (Blueprint $table) {
            $table->dropUnique(['api_key_id']);
            $table->dropIndex(['enabled']);
            $table->dropForeign(['api_key_id']);
            $table->dropColumn('api_key_id');
            $table->index(['business_id', 'enabled']);
        });
    }
};
