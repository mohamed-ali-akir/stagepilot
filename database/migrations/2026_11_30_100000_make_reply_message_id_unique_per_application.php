<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A Message-ID was unique for the whole site: the same email seen by two students (a company that answers
 * several of them at once), or one delivery error that lists two addresses of a student, could not be stored
 * twice, and the reading of that student's replies failed every morning. It is now unique per application.
 */
return new class extends Migration
{
    public function up(): void
    {
        // the new index first: the old one is only dropped once the replies are protected again
        Schema::table('replies', function (Blueprint $table) {
            $table->unique(['job_application_id', 'message_id']);
        });
        Schema::table('replies', function (Blueprint $table) {
            $table->dropUnique(['message_id']);
        });
    }

    /** Back to one Message-ID for the whole site, only while no two applications share one (nothing is deleted). */
    public function down(): void
    {
        $shared = DB::table('replies')->whereNotNull('message_id')
            ->select('message_id')->groupBy('message_id')->havingRaw('count(*) > 1')->exists();
        if ($shared) {
            throw new RuntimeException('Retour impossible : plusieurs candidatures ont reçu le même Message-ID.');
        }

        Schema::table('replies', function (Blueprint $table) {
            $table->unique('message_id');
            // MariaDB dropped its own index of the foreign key once the pair index could serve it:
            // a plain index on job_application_id must take over before the pair index goes
            if (! Schema::hasIndex('replies', ['job_application_id'])) {
                $table->index('job_application_id');
            }
        });
        Schema::table('replies', function (Blueprint $table) {
            $table->dropUnique(['job_application_id', 'message_id']);
        });
    }
};
