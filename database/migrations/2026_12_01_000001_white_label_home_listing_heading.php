<?php

use App\Models\CmsPage;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * HighLevel Marketplace clean-up: the homepage listing heading still read as a
 * software demo ("Reserve a demo site the way your guests would", eyebrow
 * "Try the guest experience"). Each field changes only when it still holds
 * that exact live text (2026-12-01), so an admin's own wording is kept.
 * down() puts the old text back.
 */
return new class extends Migration
{
    /** field in content.rentals_section => [old, new] */
    private const RULES = [
        'eyebrow_text' => ['Try the guest experience', 'Explore Whispering Pines'],
        'heading' => ['Reserve a demo site the way your guests would', 'Find your perfect campsite'],
    ];

    public function up(): void
    {
        $this->swap(false);
    }

    public function down(): void
    {
        $this->swap(true);
    }

    private function swap(bool $reverse): void
    {
        $page = DB::table('cms_pages')->where('slug', 'home-page')->first();
        if (! $page) {
            return;
        }

        $content = json_decode($page->content, true);
        if (! is_array($content) || ! is_array($content['rentals_section'] ?? null)) {
            return;
        }

        $changed = false;
        foreach (self::RULES as $field => [$old, $new]) {
            [$from, $to] = $reverse ? [$new, $old] : [$old, $new];
            if (($content['rentals_section'][$field] ?? null) === $from) {
                $content['rentals_section'][$field] = $to;
                $changed = true;
            }
        }

        if (! $changed) {
            return;
        }

        DB::table('cms_pages')->where('slug', 'home-page')->update([
            'content' => json_encode($content),
            'updated_at' => now(),
        ]);
        Cache::forget(CmsPage::cacheKey('home-page'));
    }
};
