<?php

namespace App\Services\Messaging;

use App\Integrations\GHL\GhlClient;
use App\Models\EngageCustomer;
use App\Services\GhlService;
use RuntimeException;

/**
 * Sends a text to a guest through Lead Connector's Conversations API
 * (POST conversations/messages, type SMS), from the campground's own Lead
 * Connector number. Needs the conversations/message.write scope.
 */
class LeadConnectorSmsService
{
    public const API_VERSION = 'v3';

    public function __construct(
        private GhlClient $client,
        private GhlService $ghlService,
    ) {}

    /**
     * Returns Lead Connector's message id. Throws RuntimeException with a
     * staff-readable reason when the text can't be sent.
     */
    public function send(EngageCustomer $customer, string $organizationId, string $message): ?string
    {
        if (! $customer->phone) {
            throw new RuntimeException('The guest has no phone number.');
        }

        $contactId = $customer->ghlContactIdFor($organizationId)
            ?? $this->ghlService->syncContactToGhl($customer, $organizationId);

        if (! $contactId) {
            throw new RuntimeException('The guest could not be added as a Lead Connector contact.');
        }

        try {
            $response = $this->client->post('conversations/messages', [
                'type' => 'SMS',
                'contactId' => $contactId,
                'message' => $message,
            ], [], self::API_VERSION);
        } catch (\Throwable $e) {
            throw new RuntimeException($this->readableError($e->getMessage()), 0, $e);
        }

        return $response['messageId'] ?? null;
    }

    private function readableError(string $error): string
    {
        $lower = strtolower($error);

        if (str_contains($error, '401') && str_contains($lower, 'scope')) {
            return 'Lead Connector refused to send texts. Add the "conversations/message.write" scope in Lead Connector Identifiers and in the Lead Connector app, then reconnect.';
        }

        return 'Lead Connector could not send the text: '.mb_substr($error, 0, 500);
    }
}
