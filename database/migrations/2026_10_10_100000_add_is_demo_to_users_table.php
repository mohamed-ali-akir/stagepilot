<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The public demo account: fake data, never connected to Gmail, reset every night.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('is_demo')->default(false)->index();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // the index first: SQLite refuses to drop a column that an index still uses
            $table->dropIndex(['is_demo']);
            $table->dropColumn('is_demo');
        });
    }
};
