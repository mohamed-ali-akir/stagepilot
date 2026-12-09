<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Whether the company search of this program also looks for the IT department of organizations outside IT
     * (town halls, hospitals, schools, companies of 20 employees or more): true for BTS SIO SISR, set by the seeder.
     */
    public function up(): void
    {
        Schema::table('programs', function (Blueprint $table) {
            $table->boolean('searches_it_departments')->default(false)->after('name');
        });
    }

    public function down(): void
    {
        Schema::table('programs', function (Blueprint $table) {
            $table->dropColumn('searches_it_departments');
        });
    }
};
