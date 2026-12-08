<?php

namespace Tests\Unit;

use App\Support\SiteType;
use PHPUnit\Framework\TestCase;

class SiteTypeTest extends TestCase
{
    public function test_guesses_a_type_from_category_names(): void
    {
        $this->assertSame('tent', SiteType::guessFromName('Tent Sites'));
        $this->assertSame('electric', SiteType::guessFromName('Electric Sites'));
        $this->assertSame('full_hookup', SiteType::guessFromName('Full Hookup Sites'));
        $this->assertSame('pull_thru', SiteType::guessFromName('Pull-Thru RV Sites'));
        $this->assertSame('pull_thru', SiteType::guessFromName('Pull Through'));
        $this->assertSame('cabin', SiteType::guessFromName('Cabins'));
        $this->assertSame('electric', SiteType::guessFromName('50 Amp RV'));
        $this->assertNull(SiteType::guessFromName('Default'));
        $this->assertNull(SiteType::guessFromName(null));
    }

    public function test_maps_loose_caller_words_to_types(): void
    {
        $this->assertSame(['electric'], SiteType::fromLooseWord('electric'));
        $this->assertSame(['full_hookup'], SiteType::fromLooseWord('full_hookup'));
        $this->assertSame(['full_hookup'], SiteType::fromLooseWord('Full Hookup'));
        $this->assertSame(['pull_thru'], SiteType::fromLooseWord('pull-thru'));
        $this->assertSame(SiteType::RV_TYPES, SiteType::fromLooseWord('RV'));
        $this->assertSame(SiteType::RV_TYPES, SiteType::fromLooseWord('camper'));
        $this->assertSame(SiteType::RV_TYPES, SiteType::fromLooseWord('a motor home please'));
        $this->assertSame(['tent'], SiteType::fromLooseWord('tents'));
        $this->assertSame(['cabin'], SiteType::fromLooseWord('cottage'));
        $this->assertSame([], SiteType::fromLooseWord('any'));
        $this->assertSame([], SiteType::fromLooseWord(''));
        $this->assertSame([], SiteType::fromLooseWord(null));
        $this->assertSame([], SiteType::fromLooseWord('something odd'));
    }
}
