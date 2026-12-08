<?php

namespace App\Services\Voice;

use App\Integrations\GHL\GhlServiceDetail;
use App\Models\EngageBooking;
use App\Models\EngageOrganizationLocation;
use App\Models\EngageProduct;
use App\Models\EngageProductRental;
use App\Models\EngageProductRentalCategory;
use App\Services\BookingPriceCalculator;
use App\Services\GhlBookingService;
use App\Services\GhlRentalGateway;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Open campsites for the voice agent (GET /voice/availability), using the
 * same rules as the booking site and POS: our own reservations against each
 * site's stock, Lead Connector's pricing rules and stay limits, then Lead
 * Connector's own availability check on the cheapest few.
 */
class VoiceAvailabilityService
{
    public const MAX_OPTIONS = 3;

    /** Lead Connector availability checks per call, so the agent isn't kept waiting. */
    private const MAX_LEAD_CONNECTOR_CHECKS = 5;

    /** How far before/after the asked dates to look when nothing is open. */
    public const NEAREST_SEARCH_DAYS = 14;

    public function __construct(
        private GhlRentalGateway $gateway,
        private GhlBookingService $ghlBookingService,
        private BookingPriceCalculator $calculator,
    ) {}

    /**
     * @param  list<string>  $siteTypes  empty = any type
     * @return list<array{site_id: string, name: string, site_type: ?string, nightly: float, total: float, rental: EngageProductRental}>
     */
    public function openSites(EngageOrganizationLocation $organization, string $checkIn, string $checkOut, array $siteTypes = [], ?int $guests = null, ?int $rigLength = null): array
    {
        $nights = max((int) CarbonImmutable::parse($checkIn)->diffInDays(CarbonImmutable::parse($checkOut)), 1);
        $candidates = $this->candidates($organization, $siteTypes, $guests, $rigLength);
        $booked = $this->bookedUnits($candidates, $checkIn, $checkOut);

        $free = $candidates->filter(fn (array $c) => $this->hasRoom($c['rental']->quantity, $booked[$c['rental']->id] ?? 0));

        try {
            $details = $this->gateway->fetchServiceDetails($free->map(fn ($c) => $c['rental']->ghl_id)->all());
        } catch (Throwable $e) {
            Log::warning('Voice availability: Lead Connector details unavailable, using local prices', ['error' => $e->getMessage()]);
            $details = [];
        }

        $priced = [];
        foreach ($free as $c) {
            $rental = $c['rental'];
            $detail = $rental->ghl_id ? ($details[$rental->ghl_id] ?? null) : null;
            $total = $this->stayTotal($detail, $rental, $checkIn, $checkOut, $booked[$rental->id] ?? 0, $nights);

            if ($total === null) {
                continue;
            }

            $priced[] = $c + ['total' => $total, 'nightly' => round($total / $nights, 2)];
        }

        usort($priced, fn ($a, $b) => [$a['total'], $a['name']] <=> [$b['total'], $b['name']]);

        return $this->confirmWithLeadConnector($priced, $checkIn, $checkOut);
    }

    /**
     * Whole-stay price of one site, whether or not it is free (null when the
     * stay breaks its min/max length or it has no price). The booking
     * endpoint uses it as the price ceiling for a fallback site.
     */
    public function siteTotal(array $candidate, string $checkIn, string $checkOut): ?float
    {
        $nights = max((int) CarbonImmutable::parse($checkIn)->diffInDays(CarbonImmutable::parse($checkOut)), 1);
        $rental = $candidate['rental'];

        try {
            $detail = $rental->ghl_id ? ($this->gateway->fetchServiceDetails([$rental->ghl_id])[$rental->ghl_id] ?? null) : null;
        } catch (Throwable) {
            $detail = null;
        }

        return $this->stayTotal($detail, $rental, $checkIn, $checkOut, 0, $nights);
    }

    /**
     * Closest dates with the same number of nights where at least one matching
     * site is open (our own reservations only, no Lead Connector calls).
     *
     * @return array{check_in: string, check_out: string}|null
     */
    public function nearestOpenDates(EngageOrganizationLocation $organization, string $checkIn, string $checkOut, array $siteTypes, ?int $guests, ?int $rigLength, string $timezone): ?array
    {
        $candidates = $this->candidates($organization, $siteTypes, $guests, $rigLength);
        if ($candidates->isEmpty()) {
            return null;
        }

        $nights = (int) CarbonImmutable::parse($checkIn)->diffInDays(CarbonImmutable::parse($checkOut));
        $today = CarbonImmutable::now($timezone)->toDateString();

        for ($offset = 1; $offset <= self::NEAREST_SEARCH_DAYS; $offset++) {
            foreach ([$offset, -$offset] as $shift) {
                $from = CarbonImmutable::parse($checkIn)->addDays($shift);
                if ($from->toDateString() < $today) {
                    continue;
                }
                $to = $from->addDays($nights);
                $booked = $this->bookedUnits($candidates, $from->toDateString(), $to->toDateString());

                if ($candidates->contains(fn ($c) => $this->hasRoom($c['rental']->quantity, $booked[$c['rental']->id] ?? 0))) {
                    return ['check_in' => $from->toDateString(), 'check_out' => $to->toDateString()];
                }
            }
        }

        return null;
    }

    /**
     * Active campsites of this campground matching type, guests and rig
     * length, each with its base rental.
     *
     * @return Collection<int, array{site_id: string, name: string, site_type: ?string, rental: EngageProductRental}>
     */
    public function candidates(EngageOrganizationLocation $organization, array $siteTypes, ?int $guests, ?int $rigLength): Collection
    {
        $typeByCategory = EngageProductRentalCategory::where('engage_organization_location_id', $organization->id)
            ->whereNotNull('ghl_category_id')
            ->pluck('site_type', 'ghl_category_id');

        return EngageProduct::where('engage_organization_location_id', $organization->id)
            ->where('status', 'active')
            ->whereNotNull('product_rental_id')
            ->with('rentals')
            ->get()
            ->map(function (EngageProduct $product) use ($typeByCategory) {
                $rental = $product->resolveBaseRental();

                return $rental ? [
                    'site_id' => $product->id,
                    'name' => $product->name,
                    'site_type' => $typeByCategory[$rental->service_category_id] ?? null,
                    'rental' => $rental,
                ] : null;
            })
            ->filter(fn ($c) => $c
                && $c['rental']->is_active !== false
                && ($siteTypes === [] || in_array($c['site_type'], $siteTypes, true))
                && (! $guests || $c['rental']->max_guests === null || $c['rental']->max_guests >= $guests)
                && (! $rigLength || $c['rental']->max_rig_length_ft === null || $c['rental']->max_rig_length_ft >= $rigLength))
            ->values();
    }

    /** @return array<string, int> booked units per rental id for these nights */
    private function bookedUnits(Collection $candidates, string $checkIn, string $checkOut): array
    {
        if ($candidates->isEmpty()) {
            return [];
        }

        return EngageBooking::whereIn('product_rental_id', $candidates->map(fn ($c) => $c['rental']->id))
            ->where('status', '!=', 'cancelled')
            ->where('check_in_date', '<', $checkOut)
            ->where('check_out_date', '>', $checkIn)
            ->groupBy('product_rental_id')
            ->selectRaw('product_rental_id, SUM(quantity) as booked')
            ->pluck('booked', 'product_rental_id')
            ->map(fn ($n) => (int) $n)
            ->all();
    }

    /** No stock set = no limit, same as the site map and checkout. */
    private function hasRoom(?int $stock, int $booked): bool
    {
        return $stock === null || $booked < $stock;
    }

    /**
     * Whole-stay price from Lead Connector's pricing rules (null when the stay
     * breaks the site's min/max length, or the site is full by Lead
     * Connector's own stock). Without Lead Connector details it falls back
     * to the stored listing price.
     */
    private function stayTotal(?GhlServiceDetail $detail, EngageProductRental $rental, string $checkIn, string $checkOut, int $booked, int $nights): ?float
    {
        if ($detail) {
            if (($detail->minDuration() && $nights < $detail->minDuration())
                || ($detail->maxDuration() && $nights > $detail->maxDuration())) {
                return null;
            }

            if (! $this->hasRoom($detail->quantity(), $booked)) {
                return null;
            }

            $quote = $this->calculator->quote($detail->pricingRule(), $checkIn, $checkOut, 1);
            if ((float) $quote['total_amount'] > 0) {
                return (float) $quote['total_amount'];
            }
        }

        return $rental->listing_price !== null && (float) $rental->listing_price > 0
            ? round((float) $rental->listing_price * $nights, 2)
            : null;
    }

    /** Lead Connector's availability check on the cheapest few, keeping up to MAX_OPTIONS. */
    private function confirmWithLeadConnector(array $priced, string $checkIn, string $checkOut): array
    {
        $kept = [];
        $checks = 0;

        foreach ($priced as $option) {
            if (count($kept) >= self::MAX_OPTIONS) {
                break;
            }

            $rental = $option['rental'];
            if ($rental->ghl_id && $checks < self::MAX_LEAD_CONNECTOR_CHECKS) {
                $checks++;
                try {
                    if (! $this->ghlBookingService->isRentalAvailable($rental, $checkIn, $checkOut)) {
                        continue;
                    }
                } catch (Throwable $e) {
                    // Lead Connector down: our own reservations already said it's free.
                    Log::warning('Voice availability: Lead Connector check failed', ['rental' => $rental->id, 'error' => $e->getMessage()]);
                }
            }

            $kept[] = $option;
        }

        return $kept;
    }
}
