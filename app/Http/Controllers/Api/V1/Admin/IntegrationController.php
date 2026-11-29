<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Domain\Platform\Services\IntegrationStatus;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

/** Which provider and partner integrations are on, ready, or missing settings (no secrets). */
class IntegrationController extends Controller
{
    public function __invoke(IntegrationStatus $status): JsonResponse
    {
        return response()->json(['data' => $status->all(), 'environment' => app()->environment()]);
    }
}
