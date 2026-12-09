<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** A text or email sent about a reservation (EngageBookingMessage). */
class BookingMessageResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'channel' => $this->channel,
            'purpose' => $this->purpose,
            'recipient' => $this->recipient,
            'body' => $this->body,
            'status' => $this->status,
            'error' => $this->error,
            'created_at' => $this->created_at?->toISOString(),
        ];
    }
}
