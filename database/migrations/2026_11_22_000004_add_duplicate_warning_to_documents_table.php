<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('documents', function (Blueprint $table) {
            // A duplicate warning the submitter saw and ignored, e.g.
            // "Possible duplicate of MEMO-2026-00004". Shown to the reviewer.
            $table->string('duplicate_warning')->nullable()->after('review_state');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('documents', function (Blueprint $table) {
            $table->dropColumn('duplicate_warning');
        });
    }
};
