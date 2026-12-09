<?php

namespace App\Http\Controllers\Api\V1\Voice;

use App\Http\Controllers\Controller;
use App\Http\Middleware\AuthenticateVoiceAgent;
use App\Models\EngageOrganizationLocation;
use App\Services\Voice\VoiceGuestMessenger;
use App\Services\Voice\VoiceReservationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

use function Illuminate\Support\defer;

/**
 * POST /voice/reservations — Lead Connector Voice AI Custom Action. The
 * agent can't read a POST response, so this is for the logs only; the
 * guest is told the result by text/email (VoiceGuestMessenger, run after
 * the response is sent so the agent isn't kept waiting). Always HTTP 200.
 */
class VoiceReservationController extends Controller
{
    public function __invoke(Request $request, VoiceReservationService $service, VoiceGuestMessenger $messenger): JsonResponse
    {
        /** @var EngageOrganizationLocation $organization */
        $organization = $request->attributes->get(AuthenticateVoiceAgent::ATTRIBUTE);

        $result = $service->book($organization, $request->all());
        $booking = $result['booking'];

        if ($booking) {
            $request->attributes->set(AuthenticateVoiceAgent::LOGGABLE_ATTRIBUTE, $booking);
        }

        defer(fn () => $messenger->handle($organization, $result));

        return response()->json([
            'ok' => $result['ok'],
            'outcome' => $result['outcome'],
            'reservation_id' => $booking?->id,
            'site_id' => $booking?->product_id,
            'site_name' => $booking?->product?->name,
            'requested_site' => $result['requested_site'],
            'fallback' => $result['fallback'],
            'check_in' => $booking?->check_in_date?->toDateString(),
            'check_out' => $booking?->check_out_date?->toDateString(),
            'total' => $booking ? (float) $booking->total_amount : null,
            'message' => $result['message'],
        ]);
    }
}
