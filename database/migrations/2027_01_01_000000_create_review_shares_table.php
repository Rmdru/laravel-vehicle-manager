<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The links a review of a vehicle is shared with, for a few days.
        Schema::create('review_shares', function (Blueprint $table) {
            $table->uuid('id')->primary();
            // No foreign key, as with the other records of a vehicle: vehicles are soft deleted.
            $table->foreignUuid('vehicle_id')->index();
            // Only the hash: who reads the database cannot open the links.
            $table->string('token_hash', 64)->unique();
            $table->unsignedSmallInteger('year');
            $table->unsignedTinyInteger('month')->nullable();
            $table->string('locale', 5);
            $table->boolean('with_amounts')->default(false);
            $table->boolean('with_photo')->default(false);
            // What the link shows, as it was when it was made (encrypted).
            $table->longText('snapshot');
            $table->timestamp('expires_at')->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('review_shares');
    }
};
