<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * A campground's voice agent key (Settings → Lead Connector Settings).
 * Looked up by hash; the encrypted copy is only for showing/copying it again.
 */
class VoiceAgentKey extends Model
{
    use HasUlids;

    public const PREFIX = 'cmv_';

    protected $fillable = [
        'engage_organization_location_id',
        'key_hash',
        'key_encrypted',
        'created_by',
        'last_used_at',
    ];

    protected $hidden = ['key_hash', 'key_encrypted'];

    protected function casts(): array
    {
        return [
            'key_encrypted' => 'encrypted',
            'last_used_at' => 'datetime',
        ];
    }

    public function organizationLocation(): BelongsTo
    {
        return $this->belongsTo(EngageOrganizationLocation::class, 'engage_organization_location_id');
    }

    public static function hash(string $key): string
    {
        return hash('sha256', $key);
    }

    /** Creates or replaces the organization's key; the old key stops working at once. */
    public static function generateFor(string $locationId, ?string $createdBy = null): self
    {
        $key = self::PREFIX.Str::random(48);

        return static::updateOrCreate(
            ['engage_organization_location_id' => $locationId],
            [
                'key_hash' => self::hash($key),
                'key_encrypted' => $key,
                'created_by' => $createdBy,
                'last_used_at' => null,
            ],
        );
    }

    public static function findByKey(?string $key): ?self
    {
        if (! is_string($key) || ! str_starts_with($key, self::PREFIX)) {
            return null;
        }

        return static::where('key_hash', self::hash($key))->first();
    }

    public function plainKey(): string
    {
        return (string) $this->key_encrypted;
    }
}
