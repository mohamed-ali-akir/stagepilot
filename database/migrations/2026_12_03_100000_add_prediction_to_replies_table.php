<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The category of a reply predicted by the ML service (an aid, never a decision), and the student's
     * correction, kept to retrain the model. All null until the reply is classified or corrected.
     */
    public function up(): void
    {
        Schema::table('replies', function (Blueprint $table) {
            $table->string('predicted_label', 20)->nullable()->after('body');
            $table->float('predicted_probability')->nullable()->after('predicted_label');
            $table->string('model_version', 100)->nullable()->after('predicted_probability');
            $table->timestamp('predicted_at')->nullable()->after('model_version');
            $table->string('corrected_label', 20)->nullable()->after('predicted_at');
            $table->timestamp('corrected_at')->nullable()->after('corrected_label');
        });
    }

    public function down(): void
    {
        Schema::table('replies', function (Blueprint $table) {
            $table->dropColumn(['predicted_label', 'predicted_probability', 'model_version', 'predicted_at', 'corrected_label', 'corrected_at']);
        });
    }
};
