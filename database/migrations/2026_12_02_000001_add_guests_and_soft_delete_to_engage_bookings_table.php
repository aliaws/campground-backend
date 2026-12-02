<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Guest count on every reservation (checked against the campsite's
 * capacity, engage_product_rentals.max_guests) and soft delete with who
 * deleted it, when and why. A deleted reservation drops out of every list
 * and frees its dates, but the row stays for the transactions and refunds
 * that point at it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('engage_bookings', function (Blueprint $table) {
            $table->unsignedSmallInteger('guests')->nullable()->after('quantity');
            $table->softDeletes();
            $table->unsignedBigInteger('deleted_by_user_id')->nullable()->after('deleted_at');
            $table->string('deleted_by')->nullable()->after('deleted_by_user_id');
            $table->string('delete_reason', 500)->nullable()->after('deleted_by');

            $table->foreign('deleted_by_user_id')->references('id')->on('engage_users')->nullOnDelete();
            $table->index('deleted_at');
        });
    }

    public function down(): void
    {
        Schema::table('engage_bookings', function (Blueprint $table) {
            $table->dropForeign(['deleted_by_user_id']);
            $table->dropIndex(['deleted_at']);
            $table->dropColumn(['guests', 'deleted_at', 'deleted_by_user_id', 'deleted_by', 'delete_reason']);
        });
    }
};
