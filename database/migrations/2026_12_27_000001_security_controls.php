<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('suspended_at')->nullable()->index();
            $table->unsignedInteger('session_version')->default(0);
        });
        Schema::create('security_controls', function (Blueprint $table) {
            $table->string('name')->primary();
            $table->boolean('enabled')->default(false);
        });
        DB::table('security_controls')->insert(['name' => 'payout_pause']);
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->dropIndex(['suspended_at']));
        Schema::dropIfExists('security_controls');
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn(['suspended_at', 'session_version']));
    }
};
