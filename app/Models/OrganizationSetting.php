<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One campground's own settings (Settings page). Created on first save; until
 * then forOrganization() returns an unsaved row holding the defaults.
 */
class OrganizationSetting extends Model
{
    use HasUlids;

    /** Image fields, keyed by the upload `type`. */
    public const IMAGE_FIELDS = [
        'logo_light' => 'logo_light_url',
        'logo_dark' => 'logo_dark_url',
        'favicon' => 'favicon_url',
    ];

    public const THEMES = ['light', 'dark'];

    /** Hours an unpaid Voice AI reservation holds its site (Phase 6). */
    public const DEFAULT_VOICE_HOLD_HOURS = 24;

    public const MAX_VOICE_HOLD_HOURS = 168;

    protected $fillable = [
        'engage_organization_location_id',
        'brand_subtitle',
        'accent_color',
        'default_theme',
        'hide_empty_categories',
        'receipt_header_note',
        'receipt_footer_note',
        'tax_label',
        'tax_rate',
        'currency',
        'support_url',
        'support_email',
        'show_footer_attribution',
        'voice_hold_hours',
    ];

    protected $attributes = [
        'hide_empty_categories' => true,
        'currency' => 'USD',
        'show_footer_attribution' => true,
        'voice_hold_hours' => self::DEFAULT_VOICE_HOLD_HOURS,
    ];

    protected function casts(): array
    {
        return [
            'hide_empty_categories' => 'boolean',
            'show_footer_attribution' => 'boolean',
            'tax_rate' => 'decimal:3',
            'voice_hold_hours' => 'integer',
        ];
    }

    public function organizationLocation(): BelongsTo
    {
        return $this->belongsTo(EngageOrganizationLocation::class, 'engage_organization_location_id');
    }

    /** Hours an unpaid Voice AI reservation of this organization holds its site. */
    public static function voiceHoldHoursFor(string $locationId): int
    {
        $hours = static::query()->where('engage_organization_location_id', $locationId)->value('voice_hold_hours');

        return max(1, (int) ($hours ?? self::DEFAULT_VOICE_HOLD_HOURS));
    }

    /** The organization's saved row, or an unsaved one with the defaults. */
    public static function forOrganization(string $locationId): self
    {
        return static::query()->firstOrNew(['engage_organization_location_id' => $locationId]);
    }
}
