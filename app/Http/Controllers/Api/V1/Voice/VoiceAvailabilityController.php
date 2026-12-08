<?php

namespace App\Http\Controllers\Api\V1\Voice;

use App\Http\Controllers\Controller;
use App\Http\Middleware\AuthenticateVoiceAgent;
use App\Models\EngageOrganizationLocation;
use App\Services\Voice\VoiceAvailabilityService;
use App\Support\SiteType;
use App\Support\VoiceInput;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /voice/availability — Lead Connector Voice AI Custom Action. Always
 * HTTP 200 with flat, speakable fields (the agent reads them by path:
 * summary, options.0.name, message), including for bad input.
 */
class VoiceAvailabilityController extends Controller
{
    public function __invoke(Request $request, VoiceAvailabilityService $service): JsonResponse
    {
        /** @var EngageOrganizationLocation $organization */
        $organization = $request->attributes->get(AuthenticateVoiceAgent::ATTRIBUTE);
        $timezone = $organization->timezone ?: (string) config('app.timezone');

        $stay = VoiceInput::stay($request->query(), $timezone);
        if (isset($stay['error'])) {
            return $this->answer([], $stay['error']);
        }

        $siteTypes = SiteType::fromLooseWord($request->query('site_type'));
        $guests = VoiceInput::integer($request->query('guests'));
        $rigLength = VoiceInput::integer($request->query('rig_length_ft'));

        $options = $service->openSites($organization, $stay['check_in'], $stay['check_out'], $siteTypes, $guests, $rigLength);

        if ($options === []) {
            $nearest = $service->nearestOpenDates($organization, $stay['check_in'], $stay['check_out'], $siteTypes, $guests, $rigLength, $timezone);
            $message = $nearest
                ? 'Nothing open for those dates. The closest open dates are '.VoiceInput::dateRange($nearest['check_in'], $nearest['check_out'], $timezone).'.'
                : 'Nothing open for those dates or the '.VoiceAvailabilityService::NEAREST_SEARCH_DAYS.' days around them.';

            return $this->answer([], $message, $stay, $nearest);
        }

        return $this->answer($options, '', $stay);
    }

    private function answer(array $options, string $message, array $stay = [], ?array $nearest = null): JsonResponse
    {
        $summary = collect($options)->map(fn ($o) => sprintf(
            '%s, %s a night, %s total',
            VoiceInput::speakable($o['name']),
            VoiceInput::money($o['nightly']),
            VoiceInput::money($o['total']),
        ))->implode('; ');

        return response()->json([
            'available' => $options !== [],
            'count' => count($options),
            'summary' => $summary,
            'options' => collect($options)->map(fn ($o) => [
                'site_id' => $o['site_id'],
                'name' => $o['name'],
                'site_type' => $o['site_type'],
                'nightly' => $o['nightly'],
                'total' => $o['total'],
            ])->values()->all(),
            'check_in' => $stay['check_in'] ?? null,
            'check_out' => $stay['check_out'] ?? null,
            'nights' => $stay['nights'] ?? null,
            'nearest_check_in' => $nearest['check_in'] ?? null,
            'nearest_check_out' => $nearest['check_out'] ?? null,
            'message' => $message,
        ]);
    }
}
