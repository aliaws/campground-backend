<?php

namespace Tests\Feature;

use App\Models\EngageBooking;
use App\Models\EngageOrganizationLocation;
use App\Models\WebhookLog;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Concerns\BuildsBillingFixtures;
use Tests\TestCase;

/** Phase 7: the Recent Voice AI Calls list on the Lead Connector Settings page. */
class VoiceAgentCallsTest extends TestCase
{
    use BuildsBillingFixtures;
    use DatabaseTransactions;

    private function voiceCall(EngageOrganizationLocation $org, string $event, array $payload, ?EngageBooking $booking = null): WebhookLog
    {
        $log = WebhookLog::create([
            'source' => 'voice_agent',
            'event_type' => $event,
            'status' => 'processed',
            'engage_organization_location_id' => $org->id,
            'payload' => $payload,
        ]);
        if ($booking) {
            $log->linkTo($booking);
        }

        return $log;
    }

    public function test_owner_sees_their_own_calls_summarised(): void
    {
        $org = $this->makeOrganization('Pines');
        $other = $this->makeOrganization('Other');
        $productId = $this->makeProduct($org, ['product_type' => 'SERVICE', 'name' => 'Site 5']);
        $booking = EngageBooking::findOrFail($this->makeBooking($org, $this->makeCustomer([$org]), $productId));

        $this->voiceCall($org, 'voice.availability', ['method' => 'GET', 'query' => ['check_in' => '2027-02-15', 'nights' => '2'], 'status' => 200,
            'response' => ['available' => true, 'summary' => 'I have 2 sites open.', 'check_in' => '2027-02-15', 'check_out' => '2027-02-17']]);
        $this->voiceCall($org, 'voice.reservations', ['method' => 'POST', 'body' => ['first_name' => 'Ali', 'last_name' => 'Test', 'phone' => '555'], 'status' => 200,
            'response' => ['ok' => true, 'outcome' => 'created', 'message' => 'Booked Site 5.', 'check_in' => '2027-02-15', 'check_out' => '2027-02-17']], $booking);
        $this->voiceCall($other, 'voice.ping', ['status' => 200, 'response' => ['ok' => true, 'message' => 'Connected.']]);

        $headers = $this->tokenFor($this->makeUser(['owner'], $org), $org);

        $res = $this->getJson('/api/v1/organization/voice-agent-calls', $headers)->assertOk()
            ->assertJsonPath('data.total', 2)
            ->assertJsonPath('data.data.0.type', 'reservation')
            ->assertJsonPath('data.data.0.outcome', 'created')
            ->assertJsonPath('data.data.0.ok', true)
            ->assertJsonPath('data.data.0.guest', 'Ali Test · 555')
            ->assertJsonPath('data.data.0.reservation.id', $booking->id)
            ->assertJsonPath('data.data.0.reservation.campsite', 'Site 5')
            ->assertJsonPath('data.data.1.type', 'availability')
            ->assertJsonPath('data.data.1.summary', 'I have 2 sites open.')
            ->assertJsonPath('data.data.1.stay', '2027-02-15 → 2027-02-17');
        $this->assertArrayNotHasKey('payload', $res->json('data.data.0'));

        $this->getJson('/api/v1/organization/voice-agent-calls?type=availability', $headers)->assertJsonPath('data.total', 1);

        $id = $res->json('data.data.0.id');
        $this->getJson("/api/v1/organization/voice-agent-calls/{$id}", $headers)->assertOk()
            ->assertJsonPath('data.payload.body.first_name', 'Ali')
            ->assertJsonPath('data.payload.response.outcome', 'created');
    }

    public function test_other_campgrounds_calls_and_staff_are_refused(): void
    {
        $org = $this->makeOrganization('Pines');
        $other = $this->makeOrganization('Other');
        $foreign = $this->voiceCall($other, 'voice.ping', ['status' => 200, 'response' => ['ok' => true]]);

        $owner = $this->tokenFor($this->makeUser(['owner'], $org), $org);
        $this->getJson("/api/v1/organization/voice-agent-calls/{$foreign->id}", $owner)->assertNotFound();

        $staff = $this->tokenFor($this->makeUser(['staff'], $org), $org);
        $this->getJson('/api/v1/organization/voice-agent-calls', $staff)->assertForbidden();
    }
}
