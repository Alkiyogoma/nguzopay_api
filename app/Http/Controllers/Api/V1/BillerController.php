<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Collections\Billers\AzampayBiller;
use App\Domain\Collections\Billers\CrdbBiller;
use App\Domain\Collections\Billers\NmbBiller;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Banks and Azampay Bill Pay call these. No user session: the caller's token or signature authenticates. */
class BillerController extends Controller
{
    public function crdb(Request $request, CrdbBiller $crdb): JsonResponse
    {
        return response()->json($crdb->handle($request->getContent())->toArray());
    }

    public function nmb(Request $request, NmbBiller $nmb): JsonResponse
    {
        $data = json_decode($request->getContent(), true);

        return response()->json(is_array($data) ? $nmb->handle($data) : ['body' => (object) [], 'message' => 'Malformed request', 'statusCode' => 649]);
    }

    /** Azampay Bill Pay. The middleware has checked the JWT and the Data hash. */
    public function azampayNameLookup(Request $request, AzampayBiller $azampay): JsonResponse
    {
        return response()->json($azampay->nameLookup((array) $request->json('Data')));
    }

    public function azampayPayment(Request $request, AzampayBiller $azampay): JsonResponse
    {
        return response()->json($azampay->payment((array) $request->json('Data'), (array) $request->json()->all()));
    }

    public function azampayStatusCheck(Request $request, AzampayBiller $azampay): JsonResponse
    {
        return response()->json($azampay->statusCheck((array) $request->json()->all()));
    }
}
