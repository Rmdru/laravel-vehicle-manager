<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('accidents', function (Blueprint $table) {
            // Null for the ones recorded before the kind was asked.
            $table->string('kind')->nullable();
            $table->string('repair')->nullable();
            $table->string('repaired_by')->nullable();
            $table->date('repaired_on')->nullable();
            // Not every damage has sides, or a known place, such as a chip in the windshield.
            $table->string('type', 255)->nullable()->change();
            $table->string('location', 255)->nullable()->change();
        });
    }

    public function down(): void
    {
        DB::table('accidents')->whereNull('type')->update(['type' => 'one_sided']);
        DB::table('accidents')->whereNull('location')->update(['location' => '']);

        Schema::table('accidents', function (Blueprint $table) {
            $table->dropColumn(['kind', 'repair', 'repaired_by', 'repaired_on']);
            $table->string('type', 255)->nullable(false)->change();
            $table->string('location', 255)->nullable(false)->change();
        });
    }
};
