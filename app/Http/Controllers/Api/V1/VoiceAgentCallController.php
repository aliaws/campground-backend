<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\FormatsPaginatedResponse;
use App\Http\Controllers\Controller;
use App\Http\Resources\VoiceAgentCallResource;
use App\Models\WebhookLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Recent calls from the campground's Voice AI agent (Lead Connector
 * Settings page), for troubleshooting. Only the caller's own campground.
 */
class VoiceAgentCallController extends Controller
{
    use FormatsPaginatedResponse;

    public function index(Request $request): JsonResponse
    {
        $type = array_search($request->query('type'), VoiceAgentCallResource::TYPES, true);

        $calls = WebhookLog::query()
            ->where('source', 'voice_agent')
            ->where('tenant_id', $request->user()->resolveOrganizationLocationId())
            ->when($type, fn ($q) => $q->where('event_type', $type))
            ->latest('id')
            ->paginate(min(100, max(1, (int) $request->query('per_page', 20))));

        return response()->json([
            'success' => true,
            'data' => $this->paginatedData($calls, VoiceAgentCallResource::class),
            'message' => 'Voice AI calls retrieved.',
        ]);
    }

    public function show(Request $request, string $log): JsonResponse
    {
        $call = WebhookLog::where('source', 'voice_agent')
            ->where('tenant_id', $request->user()->resolveOrganizationLocationId())
            ->find($log);

        if (! $call) {
            return response()->json(['success' => false, 'data' => null, 'message' => 'Call not found.'], 404);
        }

        return response()->json([
            'success' => true,
            'data' => new VoiceAgentCallResource($call),
            'message' => 'Voice AI call retrieved.',
        ]);
    }
}
