<?php

use Goldnead\StatamicBooking\Models\Feed;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create((new Feed)->getTable(), function (Blueprint $table) {
            $table->id();
            $table->string('label');
            $table->text('url');
            $table->boolean('active')->default(true);
            $table->json('busy')->nullable();
            $table->timestamp('fetched_at')->nullable();
            $table->string('last_error', 500)->nullable();
            $table->string('etag')->nullable();
            $table->string('last_modified')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists((new Feed)->getTable());
    }
};
