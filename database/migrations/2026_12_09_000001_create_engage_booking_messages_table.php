<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Texts and emails sent about a reservation (Voice AI confirmation, payment
 * link, "we'll call you", staff alert), so staff can see what the guest was
 * told and whether it went out. booking_id is null when nothing was booked.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('engage_booking_messages', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->uuid('engage_organization_location_id')->nullable();
            $table->foreign('engage_organization_location_id', 'engage_booking_messages_eol_fk')
                ->references('id')->on('engage_organization_locations')->nullOnDelete();
            $table->ulid('booking_id')->nullable()->index();
            $table->foreign('booking_id')->references('id')->on('engage_bookings')->nullOnDelete();
            $table->ulid('customer_id')->nullable()->index();
            $table->foreign('customer_id')->references('id')->on('engage_customers')->nullOnDelete();
            $table->string('channel', 10);   // sms | email
            $table->string('purpose', 30);   // confirmation | payment_link | callback | staff_alert
            $table->string('recipient')->nullable();
            $table->text('body')->nullable();
            $table->string('status', 10);    // sent | failed | skipped
            $table->text('error')->nullable();
            $table->string('provider_message_id')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('engage_booking_messages');
    }
};
