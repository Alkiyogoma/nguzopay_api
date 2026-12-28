<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Backfill the new `invoices:write` scope on every active merchant API key that
 * already has `payments:write` or `invoices:read` — the only keys that would
 * ever call the new POST /merchant/invoices endpoint. Revoked keys are left
 * alone; a balance-only key stays balance-only.
 *
 * Idempotent: re-running does nothing because the scope is only added when
 * missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('api_keys')
            ->whereNull('revoked_at')
            ->orderBy('id')
            ->chunkById(500, function ($keys): void {
                foreach ($keys as $row) {
                    $scopes = json_decode($row->scopes, true);
                    if (! is_array($scopes)) {
                        continue;
                    }
                    $relevant = in_array('payments:write', $scopes, true) || in_array('invoices:read', $scopes, true);
                    if (! $relevant || in_array('invoices:write', $scopes, true)) {
                        continue;
                    }
                    $scopes[] = 'invoices:write';
                    DB::table('api_keys')->where('id', $row->id)->update(['scopes' => json_encode(array_values(array_unique($scopes)))]);
                }
            });
    }

    public function down(): void
    {
        // Leaving the scope in place on down() so a repeat up() stays a no-op.
        // Revoking the scope cluster-wide would surprise merchants whose keys
        // have been edited since; portal edits are the right place to trim.
    }
};
