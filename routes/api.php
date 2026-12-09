<?php

use App\Http\Controllers\Api\V1\AmenityController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\BookingController;
use App\Http\Controllers\Api\V1\CampsiteTransactionController;
use App\Http\Controllers\Api\V1\CategoryController;
use App\Http\Controllers\Api\V1\Customer\CustomerPasswordController;
use App\Http\Controllers\Api\V1\Customer\CustomerPortalController;
use App\Http\Controllers\Api\V1\Customer\CustomerVerificationController;
use App\Http\Controllers\Api\V1\CustomerController;
use App\Http\Controllers\Api\V1\DashboardController;
use App\Http\Controllers\Api\V1\FeatureController;
use App\Http\Controllers\Api\V1\MenuItemController;
use App\Http\Controllers\Api\V1\OrganizationProfileController;
use App\Http\Controllers\Api\V1\OrganizationSettingsController;
use App\Http\Controllers\Api\V1\PermissionController;
use App\Http\Controllers\Api\V1\ProductController;
use App\Http\Controllers\Api\V1\ProductTransactionController;
use App\Http\Controllers\Api\V1\Public\OrganizationRegistrationController;
use App\Http\Controllers\Api\V1\Public\PublicBookingController;
use App\Http\Controllers\Api\V1\Public\PublicCategoryController;
use App\Http\Controllers\Api\V1\Public\PublicCmsPageController;
use App\Http\Controllers\Api\V1\Public\PublicCountryController;
use App\Http\Controllers\Api\V1\Public\PublicCustomScriptController;
use App\Http\Controllers\Api\V1\Public\PublicEngageController;
use App\Http\Controllers\Api\V1\Public\PublicOrganizationController;
use App\Http\Controllers\Api\V1\Public\PublicProductController;
use App\Http\Controllers\Api\V1\Public\PublicServiceCategoryController;
use App\Http\Controllers\Api\V1\Public\PublicServiceController;
use App\Http\Controllers\Api\V1\Public\PublicShopController;
use App\Http\Controllers\Api\V1\Public\PublicSiteMapController;
use App\Http\Controllers\Api\V1\RefundController;
use App\Http\Controllers\Api\V1\ReportController;
use App\Http\Controllers\Api\V1\ServiceCategoryController;
use App\Http\Controllers\Api\V1\ServiceController;
use App\Http\Controllers\Api\V1\SettingsController;
use App\Http\Controllers\Api\V1\SiteMapController;
use App\Http\Controllers\Api\V1\SiteMapElementController;
use App\Http\Controllers\Api\V1\SiteMapIconTypeController;
use App\Http\Controllers\Api\V1\StaffController;
use App\Http\Controllers\Api\V1\Superadmin\CmsPageController;
use App\Http\Controllers\Api\V1\Superadmin\CompressionTestController;
use App\Http\Controllers\Api\V1\Superadmin\CustomScriptController;
use App\Http\Controllers\Api\V1\Superadmin\EngageSettingsController;
use App\Http\Controllers\Api\V1\Superadmin\MailSettingsController;
use App\Http\Controllers\Api\V1\Superadmin\OrganizationController;
use App\Http\Controllers\Api\V1\Superadmin\OrganizationDataController;
use App\Http\Controllers\Api\V1\Superadmin\PricingPlanController;
use App\Http\Controllers\Api\V1\Superadmin\UsageBillingController;
use App\Http\Controllers\Api\V1\Superadmin\WebhookLogController;
use App\Http\Controllers\Api\V1\Voice\VoiceAvailabilityController;
use App\Http\Controllers\Api\V1\Voice\VoicePingController;
use App\Http\Controllers\Api\V1\Voice\VoiceReservationController;
use App\Http\Controllers\Api\V1\VoiceAgentCallController;
use App\Http\Controllers\Api\V1\VoiceAgentKeyController;
use App\Http\Controllers\Api\V1\WebhookController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    // Auth — login/register open; logout/me for any authenticated role (staff or customer)
    Route::post('/auth/register', [AuthController::class, 'register']);
    Route::post('/auth/login', [AuthController::class, 'login']);
    Route::post('/auth/logout', [AuthController::class, 'logout'])->middleware('auth:api');
    Route::get('/auth/me', [AuthController::class, 'me'])->middleware('auth:api');
    Route::post('/auth/select-organization', [AuthController::class, 'selectOrganization'])->middleware('auth:api');

    // Staff forgot/reset/change password (owner/admin/staff/superadmin) —
    // separate from the customer portal's identically-shaped /customer/*
    // flow below, since the reset link points at a different frontend page.
    Route::post('/auth/forgot-password', [AuthController::class, 'forgotPassword'])
        ->middleware('throttle:staff-forgot-password');
    Route::post('/auth/reset-password', [AuthController::class, 'resetPassword'])
        ->middleware('throttle:staff-forgot-password');
    Route::post('/auth/change-password', [AuthController::class, 'changePassword'])
        ->middleware(['auth:api', 'throttle:staff-change-password']);
    Route::post('/auth/avatar', [AuthController::class, 'uploadAvatar'])->middleware('auth:api');
    Route::delete('/auth/avatar', [AuthController::class, 'deleteAvatar'])->middleware('auth:api');

    // Webhooks (no auth - GHL calls these)
    Route::post('/webhooks/ghl', [WebhookController::class, 'ghl']);

    // GHL OAuth callback (no auth - browser redirect from GHL)
    Route::get('/settings/engage/callback', [SettingsController::class, 'handleCallback']);

    // Lead Connector Voice AI Custom Actions. The campground's voice agent
    // key (Authorization: Bearer <key>) identifies the organization; no user.
    Route::prefix('voice')->middleware(['voice.key', 'throttle:voice-agent'])->group(function () {
        Route::get('/ping', VoicePingController::class)->name('voice.ping');
        Route::get('/availability', VoiceAvailabilityController::class)->name('voice.availability');
        Route::post('/reservations', VoiceReservationController::class)->name('voice.reservations');
    });

    // Public customer booking (no auth) — customer-facing booking site
    Route::prefix('public')->group(function () {
        Route::middleware('throttle:customer-browse')->group(function () {
            Route::get('/services', [PublicServiceController::class, 'index']);
            Route::get('/services/variant/{id}', [PublicServiceController::class, 'variant']);
            Route::get('/services/{product}', [PublicServiceController::class, 'show']);
            Route::get('/categories', [PublicCategoryController::class, 'index']);
            Route::get('/service-categories', [PublicServiceCategoryController::class, 'index']);
            Route::get('/organizations', [PublicOrganizationController::class, 'index']);
            Route::get('/shop/products', [PublicProductController::class, 'index']);
            Route::get('/shop/orders/{productTransaction}', [PublicShopController::class, 'show']);
            Route::get('/pages/{slug}', [PublicCmsPageController::class, 'show']);
            Route::get('/custom-scripts', [PublicCustomScriptController::class, 'index']);
            Route::get('/engage/installation-url-template', [PublicEngageController::class, 'installationUrlTemplate']);
            Route::get('/countries', [PublicCountryController::class, 'index']);
            Route::post('/bookings/quote', [PublicBookingController::class, 'quote']);
            Route::get('/bookings/{booking}', [PublicBookingController::class, 'show']);

            // Interactive site map (customer/visitor viewer)
            Route::get('/site-maps', [PublicSiteMapController::class, 'index']);
            Route::get('/site-maps/{siteMap}', [PublicSiteMapController::class, 'show']);
            Route::get('/site-maps/{siteMap}/availability', [PublicSiteMapController::class, 'availability']);
        });
        Route::middleware('throttle:customer-booking')->group(function () {
            Route::post('/bookings', [PublicBookingController::class, 'store']);
            Route::post('/shop/checkout', [PublicShopController::class, 'checkout']);
        });

        // Self-service organization registration — see
        // OrganizationRegistrationService's doc comment for the full flow.
        // Rate limiters mirror the customer-auth ones directly above.
        Route::prefix('engage/organizations')->group(function () {
            Route::post('/register', [OrganizationRegistrationController::class, 'register'])
                ->middleware('throttle:organization-register');
            Route::post('/{organization}/complete', [OrganizationRegistrationController::class, 'complete'])
                ->middleware('throttle:organization-complete');
            Route::post('/resend-verification', [OrganizationRegistrationController::class, 'resend'])
                ->middleware('throttle:organization-resend-verification');
            Route::post('/verify-code', [OrganizationRegistrationController::class, 'verifyCode'])
                ->middleware('throttle:organization-verify');
            Route::post('/create-password', [OrganizationRegistrationController::class, 'createPassword'])
                ->middleware('throttle:organization-verify');
        });
    });

    // Customer verification / password (unauthenticated) + portal (role:customer)
    Route::prefix('customer')->group(function () {
        Route::post('/register', [CustomerVerificationController::class, 'register'])
            ->middleware('throttle:customer-register');
        Route::post('/verify-code', [CustomerVerificationController::class, 'verifyCode'])
            ->middleware('throttle:customer-verify');
        Route::post('/resend-verification', [CustomerVerificationController::class, 'resend'])
            ->middleware('throttle:customer-resend-verification');
        Route::post('/create-password', [CustomerPasswordController::class, 'createPassword'])
            ->middleware('throttle:customer-verify');
        Route::post('/forgot-password', [CustomerPasswordController::class, 'forgotPassword'])
            ->middleware('throttle:customer-forgot-password');
        Route::post('/reset-password', [CustomerPasswordController::class, 'resetPassword'])
            ->middleware('throttle:customer-forgot-password');

        Route::middleware(['auth:api', 'role:customer'])->group(function () {
            Route::post('/change-password', [CustomerPasswordController::class, 'changePassword'])
                ->middleware('throttle:customer-change-password');

            Route::get('/bookings', [CustomerPortalController::class, 'bookings']);
            Route::get('/bookings/{booking}', [CustomerPortalController::class, 'bookingShow']);
            Route::post('/bookings/{booking}/cancel', [CustomerPortalController::class, 'cancelBooking']);
            Route::get('/bookings/{booking}/invoice', [CustomerPortalController::class, 'invoice']);
            Route::get('/orders', [CustomerPortalController::class, 'orders']);
            Route::get('/orders/{order}', [CustomerPortalController::class, 'orderShow']);
            Route::put('/profile', [CustomerPortalController::class, 'updateProfile']);
            Route::post('/avatar', [CustomerPortalController::class, 'uploadAvatar']);
            Route::delete('/avatar', [CustomerPortalController::class, 'deleteAvatar']);
        });
    });

    // Tier 0 — any authenticated role, including customer: the permission
    // matrix has no secrets, and every role needs to be able to read its
    // own row.
    Route::middleware('auth:api')->group(function () {
        Route::get('/permissions', [PermissionController::class, 'index']);
        // Staff sidebar menu config (label/visibility/order) — read by every
        // staff Sidebar; edited only via PUT /superadmin/menu-items.
        Route::get('/menu-items', [MenuItemController::class, 'index']);
    });

    // Tier 1 — org-scoped day-to-day operations: owner, admin, staff.
    // superadmin is deliberately NOT in this group — that's the mechanism
    // that makes it genuinely org-less (see User::primaryLocationId()).
    // org.active rejects every request here once the actor's active
    // organization has been blocked (see EnsureOrganizationNotBlocked).
    Route::middleware(['auth:api', 'role:owner,admin,staff', 'org.active'])->group(function () {
        // Own campground settings (brand, appearance, receipts, support). Every
        // staff role reads them because the portal shows the brand.
        Route::get('/organization/settings', [OrganizationSettingsController::class, 'show'])
            ->middleware('permission:organization.settings.view');

        // Products (unified - campsites + inventory) — read + POS sell
        Route::get('/products', [ProductController::class, 'index']);
        // Must precede /products/{product} — otherwise implicit route-model
        // binding treats "lookup-by-sku" as a {product} id and 404s before
        // this route is ever matched.
        Route::get('/products/lookup-by-sku', [ProductController::class, 'lookupBySku']);
        Route::get('/products/{product}', [ProductController::class, 'show']);
        Route::get('/products/{product}/ghl-stock', [ProductController::class, 'ghlStock']);

        // Customers — normal CRUD (delete/archive/restore/bulk-sync are Tier 2)
        Route::get('/customers', [CustomerController::class, 'index']);
        Route::post('/customers', [CustomerController::class, 'store']);
        // Must be registered before GET /customers/{customer} below —
        // otherwise "archived" would be swallowed by the {customer}
        // wildcard binding (same routing-order gotcha as
        // /products/lookup-by-sku above; this is owner/admin-only, but
        // route *registration* order is independent of which middleware
        // group a route sits in, so it has to come first regardless).
        Route::middleware('role:owner,admin')->group(function () {
            Route::get('/customers/archived', [CustomerController::class, 'archived'])
                ->middleware('permission:customer.archive.view');
            Route::post('/customers/archived/{archive}/restore', [CustomerController::class, 'restoreArchived'])
                ->middleware('permission:customer.archive.restore');
        });
        Route::get('/customers/{customer}', [CustomerController::class, 'show']);
        Route::put('/customers/{customer}', [CustomerController::class, 'update']);
        Route::post('/customers/{customer}/sync-ghl', [CustomerController::class, 'syncToGhl']);

        // Services storefront (bookable SERVICE products, GHL Rentals style) — read only
        Route::get('/services', [ServiceController::class, 'index']);
        Route::get('/services/{product}', [ServiceController::class, 'show']);

        // Bookings — staff run the booking system in full
        Route::get('/bookings', [BookingController::class, 'index']);
        Route::post('/bookings/quote', [BookingController::class, 'quote']);
        Route::post('/bookings', [BookingController::class, 'store']);
        Route::get('/bookings/{booking}', [BookingController::class, 'show']);
        Route::get('/bookings/{booking}/invoice', [BookingController::class, 'invoice']);
        Route::get('/bookings/{booking}/messages', [BookingController::class, 'messages']);
        Route::patch('/bookings/{booking}/status', [BookingController::class, 'updateStatus']);
        Route::patch('/bookings/{booking}/check-in-out', [BookingController::class, 'updateCheckInOut']);
        Route::post('/bookings/{booking}/confirm', [BookingController::class, 'confirm']);
        Route::post('/bookings/{booking}/retry-invoice', [BookingController::class, 'retryInvoice']);
        Route::post('/bookings/{booking}/pay-cash', [BookingController::class, 'payCash']);
        // Staff edit: campsite, dates, guest count, guest details, notes, unpaid price.
        Route::put('/bookings/{booking}', [BookingController::class, 'update'])
            ->middleware('permission:booking.update');

        // Transactions — sole source of truth split across two tables as of
        // the 2026-08-10 refactor (no more generic /transactions*).
        Route::get('/campsite-transactions', [CampsiteTransactionController::class, 'index']);
        Route::get('/product-transactions', [ProductTransactionController::class, 'index']);
        Route::post('/product-transactions', [ProductTransactionController::class, 'store']);
        Route::get('/product-transactions/{productTransaction}', [ProductTransactionController::class, 'show']);
        Route::patch('/product-transactions/{productTransaction}/payment-status', [ProductTransactionController::class, 'updatePaymentStatus']);
        Route::get('/product-transactions/{productTransaction}/invoice', [ProductTransactionController::class, 'invoice']);

        // Categories / Service Categories / Amenities / Features — read only
        // (staff need these for POS filter chips and the booking picker)
        Route::get('/categories', [CategoryController::class, 'index']);
        Route::get('/service-categories', [ServiceCategoryController::class, 'index']);
        Route::get('/amenities', [AmenityController::class, 'index']);
        Route::get('/features', [FeatureController::class, 'index']);

        // Site maps — viewing only; editing (the map builder) is Tier 2
        Route::get('/site-maps', [SiteMapController::class, 'index']);
        Route::get('/site-maps/{siteMap}', [SiteMapController::class, 'show']);
        Route::get('/site-maps/{siteMap}/image/download', [SiteMapController::class, 'downloadImage'])
            ->middleware('permission:site_map.view');
        Route::get('/site-map-icon-types', [SiteMapIconTypeController::class, 'index']);

        // Engage OAuth — Refresh Token page, staff-visible too (2026-08-14,
        // widened from owner/admin). The Client ID/Secret it authorizes
        // against are super-admin-only global data (see Tier 3 below); this
        // is only the per-org "connect/reconnect this org's GHL location"
        // action + the redirect URL info staff need to register it in GHL.
        Route::get('/settings/engage/oauth-info', [SettingsController::class, 'getOauthInfo']);
        Route::get('/settings/engage/authorize', [SettingsController::class, 'getAuthorizeUrl']);
        Route::post('/settings/engage/refresh-token', [SettingsController::class, 'refreshToken'])
            ->middleware('permission:engage.refresh_token');

        // Tier 2 — owner/admin only, nested inside Tier 1: management,
        // deletion, and GHL-sync-triggering actions.
        Route::middleware('role:owner,admin')->group(function () {
            // Unpaid-invoice follow-up on a booking: send it again, or
            // (once unpaid for 24h+) void it and cancel the booking.
            Route::post('/bookings/{booking}/resend-invoice', [BookingController::class, 'resendInvoice'])
                ->middleware('permission:booking.invoice.resend');
            Route::post('/bookings/{booking}/void-invoice', [BookingController::class, 'voidInvoice'])
                ->middleware('permission:booking.invoice.void');
            // A booking with nothing in Lead Connector yet (no calendar
            // booking, no invoice): create and send its invoice, or cancel it.
            Route::post('/bookings/{booking}/create-invoice', [BookingController::class, 'createInvoice'])
                ->middleware('permission:booking.invoice.create');
            Route::post('/bookings/{booking}/cancel-uninvoiced', [BookingController::class, 'cancelUninvoiced'])
                ->middleware('permission:booking.cancel_uninvoiced');
            // An unpaid booking not in Lead Connector yet: create it there as Pending.
            Route::post('/bookings/{booking}/create-pending-in-lead-connector', [BookingController::class, 'createPendingInLeadConnector'])
                ->middleware('permission:booking.create_pending_in_lead_connector');
            // A paid booking that never reached Lead Connector: create it
            // there, as booked or on other dates / another campsite.
            Route::post('/bookings/{booking}/create-in-lead-connector', [BookingController::class, 'createInLeadConnector'])
                ->middleware('permission:booking.fix_lead_connector');
            Route::post('/bookings/{booking}/move-and-create-in-lead-connector', [BookingController::class, 'moveAndCreateInLeadConnector'])
                ->middleware('permission:booking.fix_lead_connector');
            // Delete (soft): removes the booking in Lead Connector first. Paid ones must be refunded first.
            Route::delete('/bookings/{booking}', [BookingController::class, 'destroy'])
                ->middleware('permission:booking.delete');

            // Refunds — recorded here, the money is sent back in Lead Connector.
            Route::get('/refunds', [RefundController::class, 'index'])
                ->middleware('permission:refund.view');
            Route::post('/refunds', [RefundController::class, 'store'])
                ->middleware('permission:refund.create');
            Route::post('/refunds/{refund}/confirm', [RefundController::class, 'confirm'])
                ->middleware('permission:refund.create');
            Route::post('/refunds/{refund}/check', [RefundController::class, 'check'])
                ->middleware('permission:refund.create');

            // Self-service — the Profile page's "Business Information"
            // section, editing the caller's OWN organization (not the
            // superadmin cross-org drill-down under /superadmin/*).
            Route::get('/organization/profile', [OrganizationProfileController::class, 'show'])
                ->middleware('permission:organization.profile.view');
            Route::put('/organization/profile', [OrganizationProfileController::class, 'update'])
                ->middleware('permission:organization.profile.update');
            Route::get('/organization/voice-agent-key', [VoiceAgentKeyController::class, 'show'])
                ->middleware('permission:voice_agent_key.manage');
            Route::post('/organization/voice-agent-key', [VoiceAgentKeyController::class, 'generate'])
                ->middleware('permission:voice_agent_key.manage');
            Route::delete('/organization/voice-agent-key', [VoiceAgentKeyController::class, 'destroy'])
                ->middleware('permission:voice_agent_key.manage');
            Route::get('/organization/voice-agent-calls', [VoiceAgentCallController::class, 'index'])
                ->middleware('permission:voice_agent_key.manage');
            Route::get('/organization/voice-agent-calls/{log}', [VoiceAgentCallController::class, 'show'])
                ->middleware('permission:voice_agent_key.manage');
            Route::put('/organization/settings', [OrganizationSettingsController::class, 'update'])
                ->middleware('permission:organization.settings.update');
            Route::post('/organization/settings/image', [OrganizationSettingsController::class, 'uploadImage'])
                ->middleware('permission:organization.settings.update');
            Route::delete('/organization/settings/image', [OrganizationSettingsController::class, 'deleteImage'])
                ->middleware('permission:organization.settings.update');
            Route::get('/organization/settings/lead-connector', [OrganizationSettingsController::class, 'leadConnectorPreview'])
                ->middleware('permission:organization.settings.update');
            Route::post('/organization/settings/lead-connector', [OrganizationSettingsController::class, 'applyLeadConnector'])
                ->middleware('permission:organization.settings.update');

            Route::post('/products', [ProductController::class, 'store']);
            Route::put('/products/{product}', [ProductController::class, 'update']);
            Route::delete('/products/{product}', [ProductController::class, 'destroy']);
            Route::post('/products/{product}/image', [ProductController::class, 'uploadImage']);
            // Full-gallery management (Manage Service's edit form) —
            // additive alongside /image above, which only ever replaces
            // the single cover photo.
            Route::post('/products/{product}/images', [ProductController::class, 'addImage']);
            Route::delete('/products/{product}/images/{position}', [ProductController::class, 'removeImage'])->whereNumber('position');
            Route::post('/products/{product}/images/{position}/cover', [ProductController::class, 'setCoverImage'])->whereNumber('position');
            Route::post('/products/{product}/categories', [ProductController::class, 'attachCategories']);
            Route::post('/products/{product}/sync-ghl', [ProductController::class, 'syncToGhl']);
            Route::post('/products/{product}/pull-ghl', [ProductController::class, 'pullFromGhl']);
            Route::post('/products/bulk-sync-ghl', [ProductController::class, 'bulkSync']);
            Route::post('/products/bulk-pull-ghl', [ProductController::class, 'bulkPull']);
            Route::post('/products/generate-skus', [ProductController::class, 'generateSkus']);

            // (archived/restore routes registered earlier, above the
            // /customers/{customer} wildcard — see the comment there.)
            Route::get('/customers/{customer}/deletion-preview', [CustomerController::class, 'deletionPreview']);
            Route::post('/customers/bulk-sync-ghl', [CustomerController::class, 'bulkSync']);
            Route::post('/customers/bulk-pull-ghl', [CustomerController::class, 'bulkPull']);
            Route::delete('/customers/{customer}', [CustomerController::class, 'destroy'])
                ->middleware('permission:customer.delete');

            Route::post('/services/pull-ghl', [ServiceController::class, 'pullFromGhl']);

            Route::get('/reports/summary', [ReportController::class, 'summary']);

            Route::get('/dashboard/summary', [DashboardController::class, 'summary'])
                ->middleware('permission:dashboard.view');

            // Owner-only dashboard entity-count summary — narrower than the
            // owner+admin role: check this Tier 2 group already enforces, so
            // gated with its own permission action rather than relying on
            // the group's role:owner,admin alone.
            Route::get('/dashboard/organization-stats', [DashboardController::class, 'organizationStats'])
                ->middleware('permission:dashboard.organization_stats.view');

            Route::post('/categories', [CategoryController::class, 'store']);
            Route::get('/categories/{category}', [CategoryController::class, 'show']);
            Route::put('/categories/{category}', [CategoryController::class, 'update']);
            Route::delete('/categories/{category}', [CategoryController::class, 'destroy']);
            Route::post('/categories/{category}/sync-ghl', [CategoryController::class, 'syncToGhl']);
            Route::post('/categories/bulk-sync-ghl', [CategoryController::class, 'bulkSync']);
            Route::post('/categories/pull-ghl', [CategoryController::class, 'pullFromGhl']);

            Route::post('/service-categories', [ServiceCategoryController::class, 'store']);
            Route::get('/service-categories/{serviceCategory}', [ServiceCategoryController::class, 'show']);
            Route::put('/service-categories/{serviceCategory}', [ServiceCategoryController::class, 'update']);
            Route::delete('/service-categories/{serviceCategory}', [ServiceCategoryController::class, 'destroy']);
            Route::post('/service-categories/pull-ghl', [ServiceCategoryController::class, 'pullFromGhl']);
            Route::post('/service-categories/{serviceCategory}/sync-ghl', [ServiceCategoryController::class, 'syncToGhl']);

            Route::post('/amenities', [AmenityController::class, 'store']);
            Route::put('/amenities/{amenity}', [AmenityController::class, 'update']);
            Route::post('/amenities/{amenity}/icon', [AmenityController::class, 'uploadIcon']);
            Route::delete('/amenities/{amenity}', [AmenityController::class, 'destroy']);

            Route::post('/features', [FeatureController::class, 'store']);
            Route::put('/features/{feature}', [FeatureController::class, 'update']);
            Route::post('/features/{feature}/icon', [FeatureController::class, 'uploadIcon']);
            Route::delete('/features/{feature}', [FeatureController::class, 'destroy']);

            Route::post('/site-maps', [SiteMapController::class, 'store']);
            Route::put('/site-maps/{siteMap}', [SiteMapController::class, 'update']);
            Route::delete('/site-maps/{siteMap}', [SiteMapController::class, 'destroy']);
            Route::post('/site-maps/{siteMap}/image', [SiteMapController::class, 'uploadImage']);
            Route::delete('/site-maps/{siteMap}/image', [SiteMapController::class, 'deleteImage']);
            Route::post('/site-maps/{siteMap}/elements', [SiteMapElementController::class, 'store']);
            Route::patch('/site-map-elements/{element}', [SiteMapElementController::class, 'update']);
            Route::delete('/site-map-elements/{element}', [SiteMapElementController::class, 'destroy']);
            Route::post('/site-map-icon-types', [SiteMapIconTypeController::class, 'store']);
            Route::delete('/site-map-icon-types/{iconType}', [SiteMapIconTypeController::class, 'destroy']);

            // Engage Identifiers (Client ID/Secret/API Version/Base
            // URL/Redirect URI/Timezone/Scopes) are super-admin-only global
            // platform data (2026-08-14, see Tier 3 below,
            // Superadmin\EngageSettingsController) — owner/admin never get
            // these at all. getAuthorizeUrl/refreshToken/getOauthInfo moved
            // up into Tier 1 above (staff-visible too); manual tokens and
            // data sync stay owner/admin-only here.
            Route::get('/settings/engage/tokens', [SettingsController::class, 'getTokens']);
            Route::post('/settings/engage/tokens', [SettingsController::class, 'saveTokens']);
            Route::post('/settings/engage/pull-ghl', [SettingsController::class, 'pullAllGhlData'])
                ->middleware('permission:engage.data_sync');
            Route::get('/settings/engage/sync-log', [SettingsController::class, 'getLatestSyncLog']);
            Route::get('/settings/custom-fields', [SettingsController::class, 'getCustomFields']);
            Route::post('/settings/custom-fields', [SettingsController::class, 'storeCustomField']);
        });
    });

    // Tier 3 — super-admin platform routes. Deliberately no org.active:
    // super-admin is org-less by design and reads across every
    // organization via an explicit {organization} route id, never the JWT
    // active-org claim.
    Route::prefix('superadmin')->middleware(['auth:api', 'role:superadmin'])->group(function () {
        // Usage-based pricing plans and estimated monthly billing
        // (docs/usage-billing.md). Estimates only — nothing is charged.
        Route::get('/billing/metrics', [UsageBillingController::class, 'metrics'])
            ->middleware('permission:billing.view');
        Route::get('/billing/status', [UsageBillingController::class, 'status'])
            ->middleware('permission:billing.view');
        Route::get('/billing/export', [UsageBillingController::class, 'export'])
            ->middleware('permission:billing.export');
        Route::post('/billing/measure', [UsageBillingController::class, 'measure'])
            ->middleware(['permission:billing.measure', 'throttle:6,1']);
        Route::get('/billing/organizations', [UsageBillingController::class, 'index'])
            ->middleware('permission:billing.view');
        Route::get('/billing/organizations/{organization}', [UsageBillingController::class, 'show'])
            ->middleware('permission:billing.view');
        Route::put('/billing/organizations/{organization}/plan', [UsageBillingController::class, 'assignPlan'])
            ->middleware('permission:billing.manage');
        Route::get('/pricing-plans', [PricingPlanController::class, 'index'])
            ->middleware('permission:pricing_plans.view');
        // Before /pricing-plans/{pricingPlan} so "pdf" isn't read as a plan id.
        Route::get('/pricing-plans/pdf', [PricingPlanController::class, 'pdf'])
            ->middleware('permission:pricing_plans.view');
        Route::post('/pricing-plans', [PricingPlanController::class, 'store'])
            ->middleware('permission:pricing_plans.manage');
        Route::get('/pricing-plans/{pricingPlan}', [PricingPlanController::class, 'show'])
            ->middleware('permission:pricing_plans.view');
        Route::put('/pricing-plans/{pricingPlan}', [PricingPlanController::class, 'update'])
            ->middleware('permission:pricing_plans.manage');
        Route::post('/pricing-plans/{pricingPlan}/activate', [PricingPlanController::class, 'activate'])
            ->middleware('permission:pricing_plans.manage');
        Route::post('/pricing-plans/{pricingPlan}/deactivate', [PricingPlanController::class, 'deactivate'])
            ->middleware('permission:pricing_plans.manage');
        Route::post('/pricing-plans/{pricingPlan}/make-default', [PricingPlanController::class, 'makeDefault'])
            ->middleware('permission:pricing_plans.manage');
        Route::delete('/pricing-plans/{pricingPlan}', [PricingPlanController::class, 'destroy'])
            ->middleware('permission:pricing_plans.manage');

        Route::get('/organizations', [OrganizationController::class, 'index']);
        Route::get('/organizations/{organization}', [OrganizationController::class, 'show']);
        Route::post('/organizations/{organization}/block', [OrganizationController::class, 'block'])
            ->middleware('permission:organization.block');
        Route::post('/organizations/{organization}/unblock', [OrganizationController::class, 'unblock'])
            ->middleware('permission:organization.unblock');
        Route::get('/organizations/{organization}/rentals', [OrganizationDataController::class, 'rentals']);
        Route::get('/organizations/{organization}/products', [OrganizationDataController::class, 'products']);
        Route::get('/organizations/{organization}/bookings', [OrganizationDataController::class, 'bookings']);
        Route::get('/organizations/{organization}/product-transactions', [OrganizationDataController::class, 'productTransactions']);
        Route::get('/organizations/{organization}/staff', [OrganizationDataController::class, 'staff']);

        // Engage Identifiers — genuinely global (2026-08-14), the
        // platform's own registered GHL marketplace app credentials, not
        // per-organization data — a standalone form, not a per-org drill-down
        // tab. Each organization's own connection status (has_token/
        // token_expires_at) is already shown on its own detail page above
        // via EngageOrganizationLocationResource, so no separate cross-org
        // list is needed here.
        Route::get('/engage-settings', [EngageSettingsController::class, 'show'])
            ->middleware('permission:engage.identifiers.view');
        Route::put('/engage-settings', [EngageSettingsController::class, 'update'])
            ->middleware('permission:engage.identifiers.update');

        // CMS pages (2026-08-14) — Terms of Service, Privacy Policy,
        // Support, About Us, Contact Us, Header, Footer. Same "genuinely
        // global" reasoning as Engage Identifiers above: one set of pages
        // for the whole platform, not per-organization.
        Route::get('/pages', [CmsPageController::class, 'index'])
            ->middleware('permission:cms.pages.view');
        Route::get('/pages/{slug}', [CmsPageController::class, 'show'])
            ->middleware('permission:cms.pages.view');
        Route::put('/pages/{slug}', [CmsPageController::class, 'update'])
            ->middleware('permission:cms.pages.update');
        Route::post('/pages/{slug}/image', [CmsPageController::class, 'uploadImage'])
            ->middleware('permission:cms.pages.update');
        Route::delete('/pages/{slug}/image', [CmsPageController::class, 'deleteImage'])
            ->middleware('permission:cms.pages.update');
        // Video / thumbnail upload in chunks (Schedule Demo page).
        Route::post('/pages/{slug}/media', [CmsPageController::class, 'uploadMedia'])
            ->middleware('permission:cms.pages.update');

        Route::put('/menu-items', [MenuItemController::class, 'update'])
            ->middleware('permission:menu.manage');

        // Mail (SMTP) settings check — read-only view of the loaded
        // config/mail.php values plus a test send that returns the real
        // transport error. Settings themselves stay in .env.
        Route::get('/mail-settings', [MailSettingsController::class, 'show'])
            ->middleware('permission:mail.settings.view');
        Route::post('/mail-settings/test', [MailSettingsController::class, 'sendTest'])
            ->middleware(['permission:mail.settings.test', 'throttle:10,1']);

        // Compression test: upload chunks plain vs gzip/deflate, and a large
        // database-built response plain vs gzip/br/zstd. Nothing is stored.
        Route::middleware('permission:compression.test')->group(function () {
            Route::get('/compression-test', [CompressionTestController::class, 'info']);
            Route::post('/compression-test/upload', [CompressionTestController::class, 'upload']);
            Route::get('/compression-test/response', [CompressionTestController::class, 'response'])
                ->middleware('throttle:60,1');
        });

        // Custom Scripts: code snippets for the customer website and/or the
        // staff portal (head, body start, body end).
        // Webhook Logs: every inbound Lead Connector webhook and outbound call, all organizations.
        Route::get('/webhook-logs/filters', [WebhookLogController::class, 'filters'])
            ->middleware('permission:webhook_logs.view');
        Route::get('/webhook-logs', [WebhookLogController::class, 'index'])
            ->middleware('permission:webhook_logs.view');
        Route::get('/webhook-logs/{webhookLog}', [WebhookLogController::class, 'show'])
            ->middleware('permission:webhook_logs.view');

        Route::get('/custom-scripts', [CustomScriptController::class, 'index'])
            ->middleware('permission:custom_scripts.view');
        Route::post('/custom-scripts', [CustomScriptController::class, 'store'])
            ->middleware('permission:custom_scripts.manage');
        Route::put('/custom-scripts/{customScript}', [CustomScriptController::class, 'update'])
            ->middleware('permission:custom_scripts.manage');
        Route::delete('/custom-scripts/{customScript}', [CustomScriptController::class, 'destroy'])
            ->middleware('permission:custom_scripts.manage');

        // Platform-level reference data, moved here from the owner/admin
        // group — same controller/path, gate changed to superadmin only.
        Route::get('/settings/countries', [SettingsController::class, 'getCountries']);
    });

    // Staff management — org-scoped only (owner/admin manage their own
    // org's staff). Super-admin no longer gets a flat cross-org /staff
    // list here (2026-08-14) — it sees staff per-organization instead, via
    // GET /superadmin/organizations/{organization}/staff on the org's own
    // drill-down page. Kept as its own top-level group (not nested inside
    // Tier 1/2) purely to match the existing route layout.
    Route::middleware(['auth:api', 'role:owner,admin', 'org.active'])->group(function () {
        Route::get('/staff', [StaffController::class, 'index']);
        Route::post('/staff', [StaffController::class, 'store']);
        Route::put('/staff/{staff}', [StaffController::class, 'update']);
        Route::delete('/staff/{staff}', [StaffController::class, 'destroy']);
    });
});
