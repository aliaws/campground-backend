<?php

namespace App\Http\Middleware;

use App\Models\EngageOrganizationLocation;
use App\Models\VoiceAgentKey;
use App\Models\WebhookLog;
use App\Services\GhlLocationContext;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * `voice.key` — authenticates Lead Connector Voice AI Custom Actions on
 * /api/v1/voice/*. The key (Authorization: Bearer <key>) identifies the
 * campground; it becomes the request's organization, including for Lead
 * Connector credentials. Every call is logged to webhook_logs (source
 * `voice_agent`) so it shows on the superadmin Webhook Logs page.
 */
class AuthenticateVoiceAgent
{
    public const ATTRIBUTE = 'voice_organization';

    /** A record the call created (e.g. the reservation); its log row links to it. */
    public const LOGGABLE_ATTRIBUTE = 'voice_loggable';

    public function handle(Request $request, Closure $next): Response
    {
        $key = VoiceAgentKey::findByKey($this->keyFrom($request));

        if (! $key) {
            return $this->refuse('Invalid or missing voice agent key.', 401);
        }

        $organization = EngageOrganizationLocation::find($key->engage_organization_location_id);

        if (! $organization || $organization->isBlocked() || $organization->isUninstalled()) {
            return $this->refuse('This campground is not active.', 403);
        }

        $request->attributes->set(self::ATTRIBUTE, $organization);
        app(GhlLocationContext::class)->set($organization->id);

        if (! $key->last_used_at || $key->last_used_at->lt(now()->subMinute())) {
            $key->forceFill(['last_used_at' => now()])->saveQuietly();
        }

        $response = $next($request);

        $this->log($request, $response, $organization->id);

        return $response;
    }

    /** `Bearer <key>`, a bare key in Authorization, or X-Api-Key. */
    private function keyFrom(Request $request): ?string
    {
        $value = $request->bearerToken()
            ?? $request->header('X-Api-Key')
            ?? $request->header('Authorization');

        return is_string($value) ? trim($value) : null;
    }

    private function refuse(string $message, int $status): JsonResponse
    {
        return response()->json(['ok' => false, 'available' => false, 'message' => $message], $status);
    }

    private function log(Request $request, Response $response, string $organizationId): void
    {
        try {
            $body = $response instanceof JsonResponse ? $response->getData(true) : null;
            $name = $request->route()?->getName() ?? 'voice.request';

            $log = WebhookLog::create([
                'source' => 'voice_agent',
                'event_type' => $name,
                'status' => $response->getStatusCode() < 400 ? 'processed' : 'failed',
                'engage_organization_location_id' => $organizationId,
                'payload' => [
                    'method' => $request->method(),
                    'path' => $request->path(),
                    'query' => $request->query(),
                    'body' => $request->isMethod('GET') ? null : $request->json()->all(),
                    'status' => $response->getStatusCode(),
                    'response' => $body,
                ],
            ]);

            if ($record = $request->attributes->get(self::LOGGABLE_ATTRIBUTE)) {
                $log->linkTo($record);
            }
        } catch (Throwable $e) {
            Log::warning('Voice agent call could not be logged', ['error' => $e->getMessage()]);
        }
    }
}
