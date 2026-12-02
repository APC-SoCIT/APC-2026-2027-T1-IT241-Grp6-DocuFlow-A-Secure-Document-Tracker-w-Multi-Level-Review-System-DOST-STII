<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('submitter_id')->constrained('users');
            $table->foreignId('first_reviewer_id')->constrained('users');
            $table->foreignId('document_type_id')->constrained('document_types');
            $table->string('reference_number', 30)->unique();
            $table->string('other_type_name', 100)->nullable();
            $table->text('description')->nullable();
            $table->unsignedTinyInteger('first_review_level');
            $table->enum('status', [
                'Pending Level 1 Review',
                'Pending Level 2 Review',
                'Pending Level 3 Review',
                'Returned to Source',
                'Cancelled by Source',
                'Approved - Complete',
            ])->index();
            $table->dateTime('date_submitted');
            $table->boolean('is_overdue')->default(false);
            $table->dateTime('created_at')->useCurrent();
            $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();
        });

        // CHECK rules are added on MySQL only, so the SQLite test database still builds.
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE documents ADD CONSTRAINT documents_first_review_level_check CHECK (first_review_level BETWEEN 1 AND 3)');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('documents');
    }
};
