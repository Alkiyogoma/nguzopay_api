<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * An action ran but did not do what was asked: a provider refused the keys, a bank debit
 * was declined, a webhook ping failed. Never answer those with 2xx and the failure in the
 * body. The response is a 4xx with {"message", "code"} like every other API error, plus
 * "data" (the record as it now stands) when the caller needs it to redraw the screen.
 *
 * Throw it after the work is saved (outside the DB transaction), so the record keeps its
 * failed state.
 */
class ActionFailed extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $errorCode = 'action_failed',
        public readonly mixed $data = null,
        public readonly int $status = 422,
    ) {
        parent::__construct($message);
    }

    /** Expected outcome, not a bug: no error log entry. */
    public function report(): bool
    {
        return true;
    }

    public function render(): JsonResponse
    {
        $body = ['message' => $this->getMessage(), 'code' => $this->errorCode];
        if ($this->data !== null) {
            $body['data'] = $this->data;
        }

        return response()->json($body, $this->status);
    }
}
