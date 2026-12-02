<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('review_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('document_version_id')->constrained('document_versions');
            $table->foreignId('reviewer_id')->constrained('users');
            $table->foreignId('covered_reviewer_id')->nullable()->constrained('users');
            $table->unsignedTinyInteger('review_level');
            $table->dateTime('assigned_at');
            $table->dateTime('opened_at')->nullable();
            $table->dateTime('ended_at')->nullable()->index();
            $table->enum('end_reason', [
                'Decided',
                'Role changed',
                'Account disabled',
                'New Division Chief',
                'OIC started',
                'OIC ended',
                'Returned by system',
                'Cancelled',
            ])->nullable();
            $table->unsignedSmallInteger('tat_working_days')->nullable();
        });

        // CHECK rules are added on MySQL only, so the SQLite test database still builds.
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE review_assignments ADD CONSTRAINT review_assignments_review_level_check CHECK (review_level BETWEEN 1 AND 3)');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('review_assignments');
    }
};
