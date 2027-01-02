<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fuel_advice', function (Blueprint $table) {
            // The advice and its reasons per country; null for an advice of before it had them.
            $table->json('countries')->nullable()->after('reasons');
        });
    }

    public function down(): void
    {
        Schema::table('fuel_advice', function (Blueprint $table) {
            $table->dropColumn('countries');
        });
    }
};
