<?php

namespace App\Domain\Collections\Services;

use App\Domain\Collections\Enums\IntentStatus;
use App\Domain\Collections\Models\PaymentAttempt;
use App\Domain\Collections\Providers\InitiationResult;
use Illuminate\Support\Facades\DB;

/** Stores what the provider answered when we sent an attempt (queued push or bank checkout). */
class AttemptOutcome
{
    public function apply(PaymentAttempt $attempt, InitiationResult $result): void
    {
        DB::transaction(function () use ($attempt, $result) {
            $attempt = PaymentAttempt::whereKey($attempt->id)->lockForUpdate()->first();

            // The webhook can beat the provider's HTTP response; never overwrite its result.
            if ($attempt->status !== IntentStatus::Pending) {
                $attempt->forceFill(['provider_reference' => $attempt->provider_reference ?? $result->providerReference])->save();

                return;
            }

            $attempt->forceFill([
                'status' => $result->status,
                'provider_reference' => $result->providerReference ?? $attempt->provider_reference,
                'error_kind' => $result->errorKind,
                'message' => $result->message ? mb_substr($result->message, 0, 255) : null,
                'response' => $result->response ?: null,
            ])->save();

            $intent = $attempt->intent()->lockForUpdate()->first();
            if ($intent->status->isOpen()) {
                $intent->forceFill([
                    'status' => $result->status,
                    'failure_reason' => $result->status === IntentStatus::Failed ? mb_substr((string) $result->message, 0, 255) : null,
                ])->save();
            }
        });
    }
}
