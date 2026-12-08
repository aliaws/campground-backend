<?php

namespace App\Http\Controllers\Api\V1\Voice;

use App\Http\Controllers\Controller;
use App\Http\Middleware\AuthenticateVoiceAgent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** GET /voice/ping — lets the campground test its key in a Custom Action. */
class VoicePingController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $organization = $request->attributes->get(AuthenticateVoiceAgent::ATTRIBUTE);

        return response()->json([
            'ok' => true,
            'campground' => $organization->name,
            'message' => "Connected to {$organization->name}.",
        ]);
    }
}
