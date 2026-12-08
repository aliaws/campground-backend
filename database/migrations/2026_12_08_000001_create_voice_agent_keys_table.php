<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One voice agent key per campground (Lead Connector Voice AI Custom Actions
 * call /api/v1/voice/* with it). The key identifies the campground, so the
 * agent never sends a location id. Stored twice: a SHA-256 hash for lookup
 * and an encrypted copy so staff can copy it again later.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('voice_agent_keys', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->uuid('engage_organization_location_id')->unique();
            $table->foreign('engage_organization_location_id')
                ->references('id')->on('engage_organization_locations')->cascadeOnDelete();
            $table->char('key_hash', 64)->unique();
            $table->text('key_encrypted');
            $table->string('created_by')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('voice_agent_keys');
    }
};
