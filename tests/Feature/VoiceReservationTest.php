<?php

namespace Tests\Feature;

use App\Integrations\GHL\GhlServiceDetail;
use App\Mail\VoiceReservationStaffAlertMail;
use App\Models\EngageBooking;
use App\Models\EngageBookingMessage;
use App\Models\EngageCustomer;
use App\Models\EngageOrganizationLocation;
use App\Models\EngageProduct;
use App\Models\EngageProductRental;
use App\Models\EngageProductRentalCategory;
use App\Models\EngageRentalTransaction;
use App\Models\VoiceAgentKey;
use App\Models\WebhookLog;
use App\Services\GhlBookingService;
use App\Services\GhlRentalGateway;
use App\Services\GhlService;
use App\Services\Messaging\LeadConnectorSmsService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Mockery;
use Tests\Concerns\BuildsBillingFixtures;
use Tests\TestCase;

/** Phases 4–5: POST /api/v1/voice/reservations and the texts/emails after it. Lead Connector is faked. */
class VoiceReservationTest extends TestCase
{
    use BuildsBillingFixtures;
    use DatabaseTransactions;

    private EngageOrganizationLocation $org;

    private string $key;

    private array $ghl = [];

    private array $takenInLeadConnector = [];

    private bool $createFails = false;

    private int $created = 0;

    /** @var list<array{phone: ?string, message: string}> */
    private array $texts = [];

    private bool $smsFails = false;

    private string $in;

    private string $out;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = $this->makeOrganization('Pines');
        $this->org->update(['timezone' => 'America/Chicago']);
        $this->key = VoiceAgentKey::generateFor($this->org->id)->plainKey();
        $this->in = CarbonImmutable::now('America/Chicago')->addDays(30)->toDateString();
        $this->out = CarbonImmutable::parse($this->in)->addDays(3)->toDateString();

        $detail = fn (string $id) => new GhlServiceDetail($this->ghl[$id]);
        $gateway = Mockery::mock(GhlRentalGateway::class);
        $gateway->shouldReceive('fetchServiceDetails')->andReturnUsing(fn (array $ids) => collect($ids)
            ->filter(fn ($id) => isset($this->ghl[$id]))->mapWithKeys(fn ($id) => [$id => $detail($id)])->all());
        $gateway->shouldReceive('fetchRentalDetail')->andReturnUsing(fn (EngageProductRental $r) => $detail($r->ghl_id));
        $this->app->instance(GhlRentalGateway::class, $gateway);

        $ghlBooking = Mockery::mock(GhlBookingService::class);
        $ghlBooking->shouldReceive('isRentalAvailable')->andReturnUsing(
            fn (EngageProductRental $r) => ! in_array($r->ghl_id, $this->takenInLeadConnector, true)
        );
        $ghlBooking->shouldReceive('createBooking')->andReturnUsing(function (EngageBooking $b) {
            if ($this->createFails) {
                throw new \RuntimeException('Lead Connector refused');
            }
            $this->created++;
            $b->forceFill(['ghl_booking_id' => 'lcb-'.Str::random(6), 'ghl_invoice_id' => 'inv-'.Str::random(6)])->save();
        });
        $ghlBooking->shouldReceive('voidInvoice');
        $ghlBooking->shouldReceive('cancelBooking');
        $this->app->instance(GhlBookingService::class, $ghlBooking);

        $sms = Mockery::mock(LeadConnectorSmsService::class);
        $sms->shouldReceive('send')->andReturnUsing(function (EngageCustomer $customer, string $orgId, string $message) {
            if ($this->smsFails) {
                throw new \RuntimeException('Lead Connector refused to send texts.');
            }
            $this->texts[] = ['phone' => $customer->phone, 'message' => $message];

            return 'msg-'.count($this->texts);
        });
        $this->app->instance(LeadConnectorSmsService::class, $sms);

        Mail::fake();
        $this->withoutDefer();
    }

    private function category(string $name, ?string $type): string
    {
        $ghlId = 'cat-'.Str::random(8);
        EngageProductRentalCategory::create(['name' => $name, 'site_type' => $type, 'ghl_category_id' => $ghlId, 'engage_organization_location_id' => $this->org->id]);

        return $ghlId;
    }

    private function site(string $name, string $category, float $nightly, array $extra = [], ?EngageOrganizationLocation $org = null): EngageProductRental
    {
        $productId = $this->makeProduct($org ?? $this->org, ['product_type' => 'SERVICE', 'name' => $name]);
        $ghlId = 'svc-'.Str::random(8);
        $rental = EngageProductRental::create($extra + [
            'product_id' => $productId, 'name' => 'Regular', 'ghl_id' => $ghlId, 'service_id' => $ghlId,
            'is_active' => true, 'service_category_id' => $category, 'quantity' => 1, 'listing_price' => $nightly,
        ]);
        EngageProduct::whereKey($productId)->update(['product_rental_id' => $rental->id]);
        $this->ghl[$ghlId] = ['_id' => $ghlId, 'quantity' => 1, 'pricingRule' => ['basePrice' => ['value' => $nightly, 'strategy' => 'per_day'], 'rules' => []]];

        return $rental;
    }

    private function book(array $body, ?string $key = null)
    {
        return $this->postJson('/api/v1/voice/reservations', $body, ['Authorization' => 'Bearer '.($key ?? $this->key)]);
    }

    private function body(array $extra = []): array
    {
        return $extra + [
            'check_in' => $this->in, 'check_out' => $this->out, 'guests' => '2',
            'first_name' => 'Jane', 'last_name' => 'Camper', 'phone' => '(555) 010-2030', 'email' => 'Jane@Example.test',
        ];
    }

    public function test_books_the_chosen_site_like_a_pos_card_booking(): void
    {
        $site = $this->site('Site 2 – Lakeside Tent', $this->category('Tent Sites', 'tent'), 42);

        $res = $this->book($this->body(['site_id' => $site->product_id, 'rig_length_ft' => '20 ft', 'notes' => 'Arriving late']))
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('outcome', 'created')
            ->assertJsonPath('site_id', $site->product_id)
            ->assertJsonPath('total', 126)
            ->assertJsonPath('fallback', false);

        $booking = EngageBooking::findOrFail($res->json('reservation_id'));
        $this->assertSame('voice_ai', $booking->source);
        $this->assertSame('pending', $booking->status);
        $this->assertSame('Voice AI', $booking->created_by);
        $this->assertSame(2, $booking->guests);
        $this->assertStringContainsString('Rig length: 20 ft.', $booking->notes);
        $this->assertStringContainsString('Arriving late', $booking->notes);
        $this->assertNotNull($booking->ghl_booking_id);
        $this->assertSame(1, $this->created);

        $customer = EngageCustomer::find($booking->customer_id);
        $this->assertSame('+15550102030', $customer->phone);
        $this->assertSame('jane@example.test', $customer->email);
        $this->assertSame('Jane Camper', $customer->name);

        $transaction = EngageRentalTransaction::where('booking_id', $booking->id)->sole();
        $this->assertSame('card', $transaction->payment_method);
        $this->assertSame($booking->ghl_invoice_id, $transaction->ghl_invoice_id);

        $log = WebhookLog::where('source', 'voice_agent')->where('event_type', 'voice.reservations')->sole();
        $this->assertSame('booking', $log->loggable_type);
        $this->assertSame($booking->id, $log->loggable_id);
    }

    public function test_calling_twice_creates_no_duplicate(): void
    {
        $site = $this->site('Site 2 – Lakeside Tent', $this->category('Tent Sites', 'tent'), 42);

        $first = $this->book($this->body(['site_id' => $site->product_id]))->assertJsonPath('outcome', 'created');
        // Same caller, phone written differently.
        $this->book($this->body(['site_id' => $site->product_id, 'phone' => '+1 555 010 2030']))
            ->assertJsonPath('ok', true)
            ->assertJsonPath('outcome', 'duplicate')
            ->assertJsonPath('reservation_id', $first->json('reservation_id'));

        $this->assertSame(1, EngageBooking::where('source', 'voice_ai')->count());
        $this->assertSame(1, $this->created);
    }

    public function test_site_taken_in_between_falls_back_to_a_same_type_site_at_no_higher_price(): void
    {
        $tent = $this->category('Tent Sites', 'tent');
        $chosen = $this->site('Site 2 – Lakeside Tent', $tent, 42);
        $this->site('Site 9 – Pricey Tent', $tent, 60);
        $same = $this->site('Site 1 – Lakeside Tent', $tent, 42);
        $this->site('Electric 1', $this->category('Electric Sites', 'electric'), 30);
        $this->takenInLeadConnector[] = $chosen->ghl_id;

        $this->book($this->body(['site_id' => $chosen->product_id]))
            ->assertJsonPath('ok', true)
            ->assertJsonPath('outcome', 'created')
            ->assertJsonPath('fallback', true)
            ->assertJsonPath('site_id', $same->product_id)
            ->assertJsonPath('requested_site', 'Site 2 – Lakeside Tent');
    }

    public function test_no_similar_site_left_books_nothing(): void
    {
        $tent = $this->category('Tent Sites', 'tent');
        $chosen = $this->site('Site 2 – Lakeside Tent', $tent, 42);
        $this->site('Site 9 – Pricey Tent', $tent, 60);
        $this->takenInLeadConnector[] = $chosen->ghl_id;

        $this->book($this->body(['site_id' => $chosen->product_id]))
            ->assertOk()
            ->assertJsonPath('ok', false)
            ->assertJsonPath('outcome', 'unavailable')
            ->assertJsonPath('reservation_id', null);

        $this->assertSame(0, EngageBooking::count());
    }

    public function test_lead_connector_refusing_keeps_nothing(): void
    {
        $site = $this->site('Site 2', $this->category('Tent Sites', 'tent'), 42);
        $this->createFails = true;

        $this->book($this->body(['site_id' => $site->product_id]))
            ->assertJsonPath('ok', false)
            ->assertJsonPath('outcome', 'failed');

        $this->assertSame(0, EngageBooking::withTrashed()->count());
    }

    public function test_matches_a_site_by_spoken_name(): void
    {
        $tent = $this->category('Tent Sites', 'tent');
        $two = $this->site('Site 2 – Lakeside Tent', $tent, 42);
        $this->site('Site 12 – Lakeside Tent', $tent, 42);
        $wooded = $this->site('Site 3 – Wooded Tent', $tent, 35);

        $this->book($this->body(['site_name' => 'site 2']))->assertJsonPath('site_id', $two->product_id);
        $this->book($this->body(['site_name' => 'the wooded tent', 'phone' => '5550109999', 'email' => null]))->assertJsonPath('site_id', $wooded->product_id);
        // Two lakeside tents and no number: not guessed.
        $this->book($this->body(['site_name' => 'lakeside tent', 'phone' => '5550108888', 'email' => null]))
            ->assertJsonPath('ok', false)->assertJsonPath('outcome', 'invalid');
    }

    public function test_bad_input_is_refused_with_a_message(): void
    {
        $site = $this->site('Site 2', $this->category('Tent Sites', 'tent'), 42);

        $this->book($this->body(['site_id' => $site->product_id, 'phone' => null, 'email' => 'not-an-email']))
            ->assertJsonPath('outcome', 'invalid')
            ->assertJsonPath('message', 'I need a phone number or email address for the reservation.');

        $this->book($this->body(['site_id' => $site->product_id, 'check_in' => null]))
            ->assertJsonPath('message', 'I need a check-in date.');

        $this->book($this->body(['site_name' => 'site 77']))->assertJsonPath('outcome', 'invalid');
        $this->assertSame(0, EngageBooking::count());
    }

    public function test_another_campgrounds_key_cannot_book_this_campgrounds_site(): void
    {
        $site = $this->site('Site 2', $this->category('Tent Sites', 'tent'), 42);
        $other = $this->makeOrganization('Other');
        $otherKey = VoiceAgentKey::generateFor($other->id)->plainKey();

        $this->book($this->body(['site_id' => $site->product_id]), $otherKey)
            ->assertJsonPath('ok', false)
            ->assertJsonPath('outcome', 'invalid');

        $this->assertSame(0, EngageBooking::count());
    }

    public function test_booking_texts_the_guest_the_confirmation_and_payment_link(): void
    {
        $site = $this->site('Site 2 – Lakeside Tent', $this->category('Tent Sites', 'tent'), 42);

        $id = $this->book($this->body(['site_id' => $site->product_id]))->assertJsonPath('outcome', 'created')->json('reservation_id');

        $this->assertCount(1, $this->texts);
        $text = $this->texts[0];
        $this->assertSame('+15550102030', $text['phone']);
        $this->assertStringContainsString("{$this->org->name}: Your reservation for Site 2 – Lakeside Tent", $text['message']);
        $this->assertStringContainsString('Total $126.00', $text['message']);
        // No pay link domain known in this test: the text points to the invoice email.
        $this->assertStringContainsString('We emailed you the invoice', $text['message']);

        $messages = EngageBookingMessage::where('booking_id', $id)->get()->keyBy('purpose');
        $this->assertSame('sent', $messages['confirmation']->status);
        $this->assertSame('msg-1', $messages['confirmation']->provider_message_id);
        // Lead Connector is faked, so no invoice email log exists: recorded as failed.
        $this->assertSame('email', $messages['payment_link']->channel);
        $this->assertSame('jane@example.test', $messages['payment_link']->recipient);
        $this->assertSame('failed', $messages['payment_link']->status);
        Mail::assertNothingSent();

        $owner = $this->makeUser(['owner'], $this->org);
        $this->getJson("/api/v1/bookings/{$id}/messages", $this->tokenFor($owner, $this->org))
            ->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_payment_link_is_in_the_text_when_known(): void
    {
        $site = $this->site('Site 2', $this->category('Tent Sites', 'tent'), 42);
        // An older booking's pay link gives the organization's invoice domain.
        $old = $this->makeBooking($this->org, $this->makeCustomer([$this->org]), $site->product_id);
        EngageBooking::whereKey($old)->update(['status' => 'cancelled', 'ghl_invoice_url' => 'https://pay.example.test/l/abc']);

        $id = $this->book($this->body(['site_id' => $site->product_id]))->json('reservation_id');
        $invoiceId = EngageBooking::find($id)->ghl_invoice_id;

        $this->assertStringContainsString("Please pay within 24 hours to keep it: https://pay.example.test/invoice/{$invoiceId}", $this->texts[0]['message']);
    }

    public function test_fallback_site_is_named_in_the_text(): void
    {
        $tent = $this->category('Tent Sites', 'tent');
        $chosen = $this->site('Site 2 – Lakeside Tent', $tent, 42);
        $this->site('Site 1 – Lakeside Tent', $tent, 42);
        $this->takenInLeadConnector[] = $chosen->ghl_id;

        $this->book($this->body(['site_id' => $chosen->product_id]))->assertJsonPath('fallback', true);

        $this->assertStringContainsString('Site 2 – Lakeside Tent was taken, so we reserved Site 1 – Lakeside Tent for you instead', $this->texts[0]['message']);
    }

    public function test_duplicate_call_sends_no_second_text(): void
    {
        $site = $this->site('Site 2', $this->category('Tent Sites', 'tent'), 42);

        $this->book($this->body(['site_id' => $site->product_id]));
        $this->book($this->body(['site_id' => $site->product_id]))->assertJsonPath('outcome', 'duplicate');

        $this->assertCount(1, $this->texts);
    }

    public function test_nothing_booked_texts_we_will_call_you_and_alerts_staff(): void
    {
        $this->org->update(['business_email' => 'office@pines.test']);
        $tent = $this->category('Tent Sites', 'tent');
        $chosen = $this->site('Site 2 – Lakeside Tent', $tent, 42);
        $this->takenInLeadConnector[] = $chosen->ghl_id;

        $this->book($this->body(['site_id' => $chosen->product_id, 'notes' => 'Two dogs']))->assertJsonPath('outcome', 'unavailable');

        $this->assertCount(1, $this->texts);
        $this->assertStringContainsString("We couldn't complete your reservation for Site 2 – Lakeside Tent", $this->texts[0]['message']);
        $this->assertStringContainsString("We'll call you shortly", $this->texts[0]['message']);

        Mail::assertSent(VoiceReservationStaffAlertMail::class, function (VoiceReservationStaffAlertMail $mail) {
            return $mail->hasTo('office@pines.test')
                && $mail->guestTexted
                && $mail->details['Phone'] === '+15550102030'
                && $mail->details['Notes'] === 'Two dogs';
        });

        $this->assertSame(['callback', 'staff_alert'], EngageBookingMessage::orderBy('purpose')->pluck('purpose')->all());
        $this->assertSame(2, EngageBookingMessage::where('status', 'sent')->whereNull('booking_id')->count());
    }

    public function test_failed_text_never_undoes_the_reservation(): void
    {
        $site = $this->site('Site 2', $this->category('Tent Sites', 'tent'), 42);
        $this->smsFails = true;

        $id = $this->book($this->body(['site_id' => $site->product_id]))->assertJsonPath('outcome', 'created')->json('reservation_id');

        $this->assertNotNull(EngageBooking::find($id));
        $message = EngageBookingMessage::where('booking_id', $id)->where('purpose', 'confirmation')->sole();
        $this->assertSame('failed', $message->status);
        $this->assertStringContainsString('refused to send texts', $message->error);
    }

    public function test_bad_input_with_a_phone_alerts_staff_without_texting(): void
    {
        $this->org->update(['business_email' => 'office@pines.test']);
        $this->site('Site 2', $this->category('Tent Sites', 'tent'), 42);

        $this->book($this->body(['site_name' => 'site 77']))->assertJsonPath('outcome', 'invalid');

        $this->assertSame([], $this->texts);
        Mail::assertSent(VoiceReservationStaffAlertMail::class, fn ($mail) => ! $mail->guestTexted);
    }

    public function test_end_to_end_availability_then_reservation_then_release(): void
    {
        $this->site('Site 2 – Lakeside Tent', $this->category('Tent Sites', 'tent'), 42);
        $ghl = Mockery::mock(GhlService::class)->makePartial();
        $ghl->shouldReceive('reconcileInvoiceStatus')->andReturnUsing(fn (EngageBooking $b) => $b);
        $this->app->instance(GhlService::class, $ghl);

        $siteId = $this->getJson("/api/v1/voice/availability?check_in={$this->in}&nights=3&site_type=tent&guests=2", ['Authorization' => 'Bearer '.$this->key])
            ->assertOk()->assertJsonPath('available', true)->json('options.0.site_id');

        $id = $this->book($this->body(['site_id' => $siteId]))->assertJsonPath('outcome', 'created')->json('reservation_id');
        $this->assertStringContainsString('Please pay within 24 hours', $this->texts[0]['message']);

        // Not yet past the hold: kept.
        $this->artisan('bookings:void-unpaid-invoices', ['--location' => $this->org->id]);
        $this->assertSame('pending', EngageBooking::find($id)->status);

        EngageBooking::whereKey($id)->update(['created_at' => now()->subHours(25)]);
        $this->artisan('bookings:void-unpaid-invoices', ['--location' => $this->org->id]);

        $this->assertSame('cancelled', EngageBooking::find($id)->status);
        $this->assertStringContainsString('was released because it wasn\'t paid in time', end($this->texts)['message']);

        // The site is open again.
        $this->getJson("/api/v1/voice/availability?check_in={$this->in}&nights=3&site_type=tent", ['Authorization' => 'Bearer '.$this->key])
            ->assertJsonPath('options.0.site_id', $siteId);
    }
}
