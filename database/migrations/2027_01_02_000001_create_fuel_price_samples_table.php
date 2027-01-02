<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The prices measured over the day, until the average of the day is
        // kept in fuel_prices: pruned after a few days.
        Schema::create('fuel_price_samples', function (Blueprint $table) {
            $table->id();
            $table->date('date');
            $table->string('country', 20);
            $table->string('fuel_type', 20);
            $table->decimal('price', 8, 3);
            $table->timestamp('created_at')->nullable();
            $table->index(['country', 'date']);
        });

        Schema::table('fuel_prices', function (Blueprint $table) {
            // How many measurements the price is the average of; null for a price that is none.
            $table->unsignedTinyInteger('samples')->nullable()->after('price');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fuel_price_samples');

        Schema::table('fuel_prices', function (Blueprint $table) {
            $table->dropColumn('samples');
        });
    }
};
