<?php

use App\Support\SiteType;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Voice agent filters (phase 2): a site type per Service Category and a max
 * rig length per campsite. Both local only (Lead Connector has neither, a
 * pull never touches them). Existing categories get a type guessed from their
 * name; no rig length is set (null = fits any rig).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('engage_product_rental_categories', function (Blueprint $table) {
            $table->string('site_type', 20)->nullable()->after('name');
        });

        Schema::table('engage_product_rentals', function (Blueprint $table) {
            $table->unsignedSmallInteger('max_rig_length_ft')->nullable()->after('max_guests');
        });

        DB::table('engage_product_rental_categories')->select(['id', 'name'])->orderBy('id')
            ->each(function ($category) {
                $type = SiteType::guessFromName($category->name);
                if ($type) {
                    DB::table('engage_product_rental_categories')->where('id', $category->id)->update(['site_type' => $type]);
                }
            });
    }

    public function down(): void
    {
        Schema::table('engage_product_rentals', function (Blueprint $table) {
            $table->dropColumn('max_rig_length_ft');
        });

        Schema::table('engage_product_rental_categories', function (Blueprint $table) {
            $table->dropColumn('site_type');
        });
    }
};
