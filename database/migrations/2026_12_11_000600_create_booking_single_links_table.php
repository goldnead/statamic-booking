<?php

use Goldnead\StatamicBooking\Models\Booking;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $prefix = Booking::tableName();
        Schema::create($prefix.'_single_links', function (Blueprint $table) use ($prefix): void {
            $table->id();
            $table->foreignId('event_type_id')->constrained(
                $prefix.'_event_types', indexName: 'booking_single_links_'.substr(sha1($prefix), 0, 12).'_event_type_fk',
            )->cascadeOnDelete();
            $table->char('token_hash', 64)->unique('booking_single_links_'.substr(sha1($prefix), 0, 12).'_token_unique');
            $table->text('token');
            $table->string('note')->nullable();
            $table->dateTime('expires_at')->nullable();
            $table->dateTime('used_at')->nullable();
            $table->string('booking_external_id', 64)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(Booking::tableName().'_single_links');
    }
};
