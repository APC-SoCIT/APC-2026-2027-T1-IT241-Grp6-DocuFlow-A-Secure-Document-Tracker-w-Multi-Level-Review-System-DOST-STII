<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_feedback', function (Blueprint $table) {
            $table->id();
            $table->foreignId('document_version_id')->constrained('document_versions');
            $table->unsignedTinyInteger('review_level');
            $table->enum('status', [
                'Generated',
                'AI off',
                'AI unavailable',
                'Type not selected',
                'No readable file',
            ]);
            $table->text('preliminary_remarks')->nullable();
            $table->dateTime('created_at')->useCurrent();

            $table->unique(['document_version_id', 'review_level']);
        });

        // CHECK rules are added on MySQL only, so the SQLite test database still builds.
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE ai_feedback ADD CONSTRAINT ai_feedback_review_level_check CHECK (review_level BETWEEN 1 AND 3)');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_feedback');
    }
};
