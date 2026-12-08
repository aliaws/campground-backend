<?php

namespace App\Support;

/**
 * Campsite types the voice agent asks for. Set per Service Category
 * (engage_product_rental_categories.site_type); local only, Lead Connector
 * has no such field.
 */
final class SiteType
{
    public const TENT = 'tent';

    public const ELECTRIC = 'electric';

    public const FULL_HOOKUP = 'full_hookup';

    public const PULL_THRU = 'pull_thru';

    public const CABIN = 'cabin';

    public const LABELS = [
        self::TENT => 'Tent',
        self::ELECTRIC => 'Electric',
        self::FULL_HOOKUP => 'Full hookup',
        self::PULL_THRU => 'Pull-thru',
        self::CABIN => 'Cabin',
    ];

    /** Types an RV / camper / trailer can use. */
    public const RV_TYPES = [self::ELECTRIC, self::FULL_HOOKUP, self::PULL_THRU];

    /** Loose words a caller may use, mapped to the types they cover. */
    private const SYNONYMS = [
        'rv' => self::RV_TYPES,
        'rvs' => self::RV_TYPES,
        'camper' => self::RV_TYPES,
        'motorhome' => self::RV_TYPES,
        'motor home' => self::RV_TYPES,
        'trailer' => self::RV_TYPES,
        'travel trailer' => self::RV_TYPES,
        'fifth wheel' => self::RV_TYPES,
        '5th wheel' => self::RV_TYPES,
        'van' => self::RV_TYPES,
        'campervan' => self::RV_TYPES,
        'primitive' => [self::TENT],
        'tents' => [self::TENT],
        'cottage' => [self::CABIN],
        'yurt' => [self::CABIN],
        'lodge' => [self::CABIN],
        'cabins' => [self::CABIN],
        'hookup' => [self::FULL_HOOKUP],
        'hook up' => [self::FULL_HOOKUP],
        'full hook up' => [self::FULL_HOOKUP],
        'pull through' => [self::PULL_THRU],
        'power' => [self::ELECTRIC],
    ];

    public static function all(): array
    {
        return array_keys(self::LABELS);
    }

    /** Best guess from a Service Category name ("Pull-Thru RV Sites" → pull_thru), or null. */
    public static function guessFromName(?string $name): ?string
    {
        $name = mb_strtolower((string) $name);

        return match (true) {
            (bool) preg_match('/pull[\s\-_]*(thru|through)/', $name) => self::PULL_THRU,
            (bool) preg_match('/full[\s\-_]*hook/', $name) => self::FULL_HOOKUP,
            (bool) preg_match('/electric|\bpower\b|\b(30|50)[\s\-]*amp/', $name) => self::ELECTRIC,
            (bool) preg_match('/cabin|cottage|yurt|lodge/', $name) => self::CABIN,
            (bool) preg_match('/\btents?\b|primitive/', $name) => self::TENT,
            default => null,
        };
    }

    /**
     * What a caller asked for, as the types it covers. An empty array means
     * any type ("any", nothing said, or a word we don't recognise).
     *
     * @return list<string>
     */
    public static function fromLooseWord(?string $word): array
    {
        $word = trim(preg_replace('/[\s\-_]+/', ' ', mb_strtolower((string) $word)));

        if ($word === '' || $word === 'any') {
            return [];
        }

        $key = str_replace(' ', '_', $word);
        if (isset(self::LABELS[$key])) {
            return [$key];
        }

        if (isset(self::SYNONYMS[$word])) {
            return self::SYNONYMS[$word];
        }

        // "rv site", "a camper please", "tent spot": look for a known word inside.
        foreach (self::SYNONYMS as $synonym => $types) {
            if (preg_match('/\b'.preg_quote($synonym, '/').'\b/', $word)) {
                return $types;
            }
        }

        $guess = self::guessFromName($word);

        return $guess ? [$guess] : [];
    }
}
