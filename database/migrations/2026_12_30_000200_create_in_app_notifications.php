<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bell-style notifications the portal and the admin back-office show. Each row is for one person
 * (user_id) so marking it read is per-person; audience says which inbox it belongs in.
 * Keeps its own table rather than Laravel's generic `notifications` table so we can filter cheaply
 * (unread count by audience) and hook the sidebar bell without a morph lookup.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('in_app_notifications', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('audience', 10);               // "user" (merchant portal) | "admin" (NGUZO back-office)
            $table->string('type', 40);                   // e.g. "support.opened" | "support.answered"
            $table->string('title', 150);
            $table->text('body')->nullable();
            $table->string('href', 300)->nullable();      // deep-link into the portal / admin
            $table->timestamp('read_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'audience', 'read_at']);
            $table->index(['audience', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('in_app_notifications');
    }
};
