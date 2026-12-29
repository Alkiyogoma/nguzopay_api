<?php

namespace App\Domain\Platform\Services;

use App\Domain\Identity\Models\User;
use App\Domain\Platform\Models\InAppNotification;

/**
 * Writes bell-style notifications. toUser targets one person; toAdmins fans out to every
 * platform admin so each one can mark it read for themselves.
 */
class InAppNotifier
{
    /** @param  array{type: string, title: string, body?: ?string, href?: ?string}  $payload */
    public function toUser(User $user, array $payload): InAppNotification
    {
        return InAppNotification::create([
            'user_id' => $user->id,
            'audience' => InAppNotification::AUDIENCE_USER,
            'type' => $payload['type'],
            'title' => $payload['title'],
            'body' => $payload['body'] ?? null,
            'href' => $payload['href'] ?? null,
        ]);
    }

    /** @param  array{type: string, title: string, body?: ?string, href?: ?string}  $payload */
    public function toAdmins(array $payload): int
    {
        $admins = User::where('is_platform_admin', true)->pluck('id');
        if ($admins->isEmpty()) {
            return 0;
        }
        $now = now();
        $rows = $admins->map(fn ($id) => [
            'id' => (string) \Illuminate\Support\Str::ulid(),
            'user_id' => $id,
            'audience' => InAppNotification::AUDIENCE_ADMIN,
            'type' => $payload['type'],
            'title' => $payload['title'],
            'body' => $payload['body'] ?? null,
            'href' => $payload['href'] ?? null,
            'created_at' => $now,
            'updated_at' => $now,
        ])->all();
        InAppNotification::insert($rows);

        return count($rows);
    }
}
