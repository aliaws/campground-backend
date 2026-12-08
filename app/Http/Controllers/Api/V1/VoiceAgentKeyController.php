<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\VoiceAgentKey;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The caller's own campground voice agent key (Settings → Lead Connector
 * Settings). Owner/admin only: the key can create reservations.
 */
class VoiceAgentKeyController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $key = VoiceAgentKey::where('engage_organization_location_id', $this->locationId($request))->first();

        return $this->respond($key);
    }

    public function generate(Request $request): JsonResponse
    {
        $existed = VoiceAgentKey::where('engage_organization_location_id', $this->locationId($request))->exists();
        $key = VoiceAgentKey::generateFor($this->locationId($request), User::createdByLabel($request->user(), ''));

        return $this->respond($key, $existed
            ? 'New voice agent key created. The old key no longer works; update it in Lead Connector.'
            : 'Voice agent key created.');
    }

    public function destroy(Request $request): JsonResponse
    {
        VoiceAgentKey::where('engage_organization_location_id', $this->locationId($request))->delete();

        return $this->respond(null, 'Voice agent key removed. The voice agent can no longer reach this campground.');
    }

    private function locationId(Request $request): string
    {
        return $request->user()->resolveOrganizationLocationId();
    }

    private function respond(?VoiceAgentKey $key, string $message = ''): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => [
                'key' => $key?->plainKey(),
                'created_at' => $key?->updated_at?->toIso8601String(),
                'created_by' => $key?->created_by,
                'last_used_at' => $key?->last_used_at?->toIso8601String(),
                'base_url' => rtrim((string) config('app.public_url'), '/').'/api/v1/voice',
            ],
            'message' => $message,
        ]);
    }
}
