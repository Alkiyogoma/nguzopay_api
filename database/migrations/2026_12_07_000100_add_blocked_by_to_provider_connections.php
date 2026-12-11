<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** P1-1: who at NGUZO switched a provider off for a business. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('provider_connections', function (Blueprint $table) {
            $table->foreignUlid('blocked_by')->nullable()->after('blocked_reason')->constrained('users')->nullOnDelete();
            $table->index('blocked_at');
        });
    }

    public function down(): void
    {
        Schema::table('provider_connections', function (Blueprint $table) {
            $table->dropIndex(['blocked_at']);
            $table->dropConstrainedForeignId('blocked_by');
        });
    }
};
