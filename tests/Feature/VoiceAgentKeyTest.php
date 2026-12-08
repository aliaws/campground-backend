<?php

namespace Tests\Feature;

use App\Models\VoiceAgentKey;
use App\Models\WebhookLog;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Concerns\BuildsBillingFixtures;
use Tests\TestCase;

class VoiceAgentKeyTest extends TestCase
{
    use BuildsBillingFixtures;
    use DatabaseTransactions;

    public function test_owner_generates_copies_regenerates_and_removes_the_key(): void
    {
        $org = $this->makeOrganization('Pines');
        $owner = $this->makeUser(['owner'], $org);
        $auth = $this->tokenFor($owner, $org);

        $this->getJson('/api/v1/organization/voice-agent-key', $auth)
            ->assertOk()->assertJsonPath('data.key', null);

        $first = $this->postJson('/api/v1/organization/voice-agent-key', [], $auth)->assertOk()->json('data.key');
        $this->assertStringStartsWith('cmv_', $first);

        // Shown again later, so it can be copied.
        $this->getJson('/api/v1/organization/voice-agent-key', $auth)->assertJsonPath('data.key', $first);

        $second = $this->postJson('/api/v1/organization/voice-agent-key', [], $auth)->assertOk()->json('data.key');
        $this->assertNotSame($first, $second);
        $this->assertSame(1, VoiceAgentKey::where('engage_organization_location_id', $org->id)->count());

        $this->getJson('/api/v1/voice/ping', ['Authorization' => "Bearer {$first}"])->assertStatus(401);
        $this->getJson('/api/v1/voice/ping', ['Authorization' => "Bearer {$second}"])
            ->assertOk()->assertJsonPath('campground', $org->name);

        $this->deleteJson('/api/v1/organization/voice-agent-key', [], $auth)->assertOk();
        $this->getJson('/api/v1/voice/ping', ['Authorization' => "Bearer {$second}"])->assertStatus(401);
    }

    public function test_staff_cannot_see_or_create_the_key(): void
    {
        $org = $this->makeOrganization('Pines');
        $staff = $this->makeUser(['staff'], $org);

        $this->getJson('/api/v1/organization/voice-agent-key', $this->tokenFor($staff, $org))->assertForbidden();
        $this->postJson('/api/v1/organization/voice-agent-key', [], $this->tokenFor($staff, $org))->assertForbidden();
    }

    public function test_key_identifies_its_own_campground_only(): void
    {
        $a = $this->makeOrganization('A');
        $b = $this->makeOrganization('B');
        $keyA = VoiceAgentKey::generateFor($a->id)->plainKey();
        $keyB = VoiceAgentKey::generateFor($b->id)->plainKey();

        $this->getJson('/api/v1/voice/ping', ['Authorization' => "Bearer {$keyA}"])->assertJsonPath('campground', $a->name);
        $this->getJson('/api/v1/voice/ping', ['Authorization' => "Bearer {$keyB}"])->assertJsonPath('campground', $b->name);
    }

    public function test_missing_wrong_or_blocked_keys_are_refused(): void
    {
        $org = $this->makeOrganization('Pines');
        $key = VoiceAgentKey::generateFor($org->id)->plainKey();

        $this->getJson('/api/v1/voice/ping')->assertStatus(401)->assertJsonPath('ok', false);
        $this->getJson('/api/v1/voice/ping', ['Authorization' => 'Bearer cmv_wrong'])->assertStatus(401);

        // A bare key (no "Bearer") and the X-Api-Key header also work.
        $this->getJson('/api/v1/voice/ping', ['Authorization' => $key])->assertOk();
        $this->getJson('/api/v1/voice/ping', ['X-Api-Key' => $key])->assertOk();

        $org->forceFill(['status' => 'blocked'])->save();
        $this->getJson('/api/v1/voice/ping', ['Authorization' => "Bearer {$key}"])->assertStatus(403);
    }

    public function test_calls_are_logged_against_the_campground_without_the_key(): void
    {
        $org = $this->makeOrganization('Pines');
        $key = VoiceAgentKey::generateFor($org->id)->plainKey();

        $this->getJson('/api/v1/voice/ping?x=1', ['Authorization' => "Bearer {$key}"])->assertOk();

        $log = WebhookLog::where('source', 'voice_agent')->latest('created_at')->first();
        $this->assertSame('voice.ping', $log->event_type);
        $this->assertSame($org->id, $log->engage_organization_location_id);
        $this->assertSame(['x' => '1'], $log->payload['query']);
        $this->assertStringNotContainsString($key, json_encode($log->payload));
        $this->assertNotNull(VoiceAgentKey::where('engage_organization_location_id', $org->id)->value('last_used_at'));
    }
}
