<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_knowledge', function (Blueprint $table) {
            $table->id();
            $table->foreignId('source_review_id')->nullable()->unique()->constrained('reviews');
            $table->foreignId('source_suggestion_id')->nullable()->unique()->constrained('ai_suggestions');
            $table->foreignId('document_type_id')->constrained('document_types');
            $table->foreignId('decided_by_id')->nullable()->constrained('users');
            $table->unsignedTinyInteger('review_level');
            $table->enum('entry_type', ['Marked remark', 'Modified suggestion', 'Flagged suggestion']);
            $table->text('knowledge_text');
            $table->enum('status', ['Pending', 'Active', 'Disabled', 'Rejected'])->default('Pending');
            $table->dateTime('created_at')->useCurrent();
            $table->dateTime('decided_at')->nullable();
        });

        // CHECK rules are added on MySQL only, so the SQLite test database still builds.
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE ai_knowledge ADD CONSTRAINT ai_knowledge_review_level_check CHECK (review_level BETWEEN 1 AND 3)');
            // Each entry comes from exactly one source: a review or an AI suggestion.
            DB::statement('ALTER TABLE ai_knowledge ADD CONSTRAINT ai_knowledge_one_source_check CHECK ((source_review_id IS NULL) <> (source_suggestion_id IS NULL))');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_knowledge');
    }
};
