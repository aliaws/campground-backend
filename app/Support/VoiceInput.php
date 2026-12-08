<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Throwable;

/**
 * Loose parsing of what the voice agent sends. Parameters are filled in by
 * the AI from the conversation, so they may be "June 12", "4 people" or
 * "32 ft" rather than clean values. Errors come back as a sentence the agent
 * can say to the caller.
 */
final class VoiceInput
{
    public const MAX_NIGHTS = 60;

    /** A date as Y-m-d, or null. A date without a year that has already passed means next year. */
    public static function date(mixed $value, string $timezone): ?string
    {
        if (! is_string($value) && ! is_numeric($value)) {
            return null;
        }

        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }

        try {
            $today = CarbonImmutable::now($timezone)->startOfDay();
            $date = CarbonImmutable::parse($value, $timezone)->startOfDay();

            if (! preg_match('/\b\d{4}\b/', $value) && $date->lt($today)) {
                $date = $date->addYear();
            }

            return $date->toDateString();
        } catch (Throwable) {
            return null;
        }
    }

    /** First whole number in the value ("4 people" → 4, "32ft" → 32), or null. */
    public static function integer(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_float($value)) {
            return (int) round($value);
        }

        if (is_string($value) && preg_match('/\d+/', $value, $m)) {
            return (int) $m[0];
        }

        return null;
    }

    /**
     * Check-in/check-out from check_in plus check_out, or check_in plus nights.
     *
     * @return array{check_in: string, check_out: string, nights: int}|array{error: string}
     */
    public static function stay(array $input, string $timezone): array
    {
        $checkIn = self::date($input['check_in'] ?? null, $timezone);
        if (! $checkIn) {
            return ['error' => 'I need a check-in date.'];
        }

        $today = CarbonImmutable::now($timezone)->toDateString();
        if ($checkIn < $today) {
            return ['error' => 'That check-in date has already passed. What date would you like to arrive?'];
        }

        $checkOut = self::date($input['check_out'] ?? null, $timezone);
        if ($checkOut && $checkOut <= $checkIn && ! preg_match('/\b\d{4}\b/', (string) $input['check_out'])) {
            // "June 3" after a check-in of "December 30": the next one.
            $candidate = CarbonImmutable::parse($checkOut)->addYear()->toDateString();
            $checkOut = $candidate > $checkIn ? $candidate : $checkOut;
        }

        if (! $checkOut) {
            $nights = self::integer($input['nights'] ?? null);
            if (! $nights || $nights < 1) {
                return ['error' => 'I need a check-out date or the number of nights.'];
            }
            $checkOut = CarbonImmutable::parse($checkIn)->addDays($nights)->toDateString();
        }

        if ($checkOut <= $checkIn) {
            return ['error' => 'The check-out date must be after the check-in date.'];
        }

        $nights = (int) CarbonImmutable::parse($checkIn)->diffInDays(CarbonImmutable::parse($checkOut));
        if ($nights > self::MAX_NIGHTS) {
            return ['error' => 'That stay is longer than we can book by phone. Please call the campground for long stays.'];
        }

        return ['check_in' => $checkIn, 'check_out' => $checkOut, 'nights' => $nights];
    }

    /** Phone as +1XXXXXXXXXX for North American numbers (how customers are stored), else +digits; null if too short. */
    public static function phone(mixed $value): ?string
    {
        if (! is_string($value) && ! is_numeric($value)) {
            return null;
        }

        $raw = trim((string) $value);
        $digits = preg_replace('/\D+/', '', $raw);

        if (strlen($digits) === 10) {
            return '+1'.$digits;
        }

        if (strlen($digits) === 11 && str_starts_with($digits, '1')) {
            return '+'.$digits;
        }

        return strlen($digits) >= 8 ? '+'.$digits : null;
    }

    public static function email(mixed $value): ?string
    {
        $email = is_string($value) ? strtolower(trim(str_replace(' ', '', $value))) : '';

        return filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null;
    }

    /** "$42" or "$42.50". */
    public static function money(float $amount): string
    {
        return '$'.(fmod(round($amount, 2), 1.0) === 0.0 ? number_format($amount, 0) : number_format($amount, 2));
    }

    /** "Jun 14–17", or "Jun 30–Jul 3" across months, with the year only when it isn't this year. */
    public static function dateRange(string $checkIn, string $checkOut, string $timezone): string
    {
        $from = CarbonImmutable::parse($checkIn);
        $to = CarbonImmutable::parse($checkOut);
        $thisYear = CarbonImmutable::now($timezone)->year;
        $suffix = $to->year !== $thisYear ? ', '.$to->year : '';

        $end = $from->month === $to->month && $from->year === $to->year ? $to->format('j') : $to->format('M j');

        return $from->format('M j').'–'.$end.$suffix;
    }

    /** "Site 2 – Lakeside Tent" → "Site 2 Lakeside Tent" for reading aloud. */
    public static function speakable(string $name): string
    {
        return trim(preg_replace('/\s+/', ' ', preg_replace('/\s*[–—|\-]\s*/u', ' ', $name)));
    }
}
