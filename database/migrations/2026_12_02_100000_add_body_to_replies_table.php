<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The text of a reply linked to an application (quoted part removed, at most 10,000 characters), kept to
     * classify replies. Null when it was never downloaded: bounces, older replies, or a failed download.
     */
    public function up(): void
    {
        Schema::table('replies', function (Blueprint $table) {
            $table->text('body')->nullable()->after('subject');
        });
    }

    public function down(): void
    {
        Schema::table('replies', function (Blueprint $table) {
            $table->dropColumn('body');
        });
    }
};
