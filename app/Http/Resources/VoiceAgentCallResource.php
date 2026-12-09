<?php

namespace App\Http\Resources;

use App\Models\EngageBooking;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One call from the campground's Voice AI agent (a webhook_logs row with
 * source voice_agent), summarised for staff. `payload` (what was asked and
 * answered) is only included on the single-call endpoint.
 */
class VoiceAgentCallResource extends JsonResource
{
    public const TYPES = ['voice.ping' => 'ping', 'voice.availability' => 'availability', 'voice.reservations' => 'reservation'];

    public function toArray(Request $request): array
    {
        $payload = (array) $this->payload;
        $response = (array) ($payload['response'] ?? []);
        $input = $this->event_type === 'voice.reservations'
            ? (array) ($payload['body'] ?? [])
            : (array) ($payload['query'] ?? []);
        $type = self::TYPES[$this->event_type] ?? 'other';

        $booking = $this->loggable_type === 'booking' && $this->loggable_id
            ? EngageBooking::withTrashed()->with('product')->find($this->loggable_id)
            : null;

        return [
            'id' => $this->id,
            'created_at' => $this->created_at?->toISOString(),
            'type' => $type,
            'http_status' => $payload['status'] ?? null,
            'ok' => $this->outcomeOk($type, $response, $payload['status'] ?? null),
            'outcome' => $response['outcome'] ?? null,
            'summary' => $this->summary($type, $response),
            'guest' => $this->guest($input),
            'stay' => $this->stay($input, $response),
            'reservation' => $booking ? [
                'id' => $booking->id,
                'campsite' => $booking->product?->name,
                'status' => $booking->status,
                'deleted' => $booking->trashed(),
            ] : null,
            'payload' => $this->when((bool) $request->route('log'), fn () => [
                'method' => $payload['method'] ?? null,
                'path' => $payload['path'] ?? null,
                'query' => $payload['query'] ?? [],
                'body' => $payload['body'] ?? null,
                'response' => $response,
            ]),
        ];
    }

    private function outcomeOk(string $type, array $response, mixed $status): bool
    {
        if (is_int($status) && $status >= 400) {
            return false;
        }

        return match ($type) {
            'availability' => (bool) ($response['available'] ?? false),
            default => (bool) ($response['ok'] ?? false),
        };
    }

    private function summary(string $type, array $response): ?string
    {
        $text = match ($type) {
            'availability' => $response['summary'] ?? $response['message'] ?? null,
            default => $response['message'] ?? null,
        };

        return $text !== null ? mb_substr((string) $text, 0, 300) : null;
    }

    private function guest(array $input): ?string
    {
        $name = trim(trim((string) ($input['first_name'] ?? '')).' '.trim((string) ($input['last_name'] ?? ''))) ?: trim((string) ($input['name'] ?? ''));
        $contact = trim((string) ($input['phone'] ?? '')) ?: trim((string) ($input['email'] ?? ''));
        $parts = array_filter([$name, $contact]);

        return $parts ? implode(' · ', $parts) : null;
    }

    private function stay(array $input, array $response): ?string
    {
        $in = $response['check_in'] ?? ($input['check_in'] ?? null);
        $out = $response['check_out'] ?? ($input['check_out'] ?? null);
        if (! $in) {
            return null;
        }
        if ($out) {
            return "{$in} → {$out}";
        }

        return isset($input['nights']) ? "{$in}, {$input['nights']} nights" : (string) $in;
    }
}
