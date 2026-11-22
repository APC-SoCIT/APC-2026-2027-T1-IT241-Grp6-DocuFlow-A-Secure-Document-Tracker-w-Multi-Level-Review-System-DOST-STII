<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Where a document's review starts, and with whom. A Document Source starts
 * at Level 1 with an L1, an Immediate Supervisor (L1) at Level 2 with an L2,
 * and a Section Head (L2) at Level 3 with the Division Chief (L3).
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('documents', function (Blueprint $table) {
            $table->unsignedTinyInteger('first_review_level')->default(1)->after('current_review_level');
            $table->foreignId('first_reviewer_id')->nullable()->after('first_review_level')->constrained('users')->nullOnDelete();
        });

        // Every document so far started at Level 1. Its first reviewer is the
        // L1 of its earliest Level 1 review, or the L1 it is waiting for now.
        $documents = DB::table('documents')->select('id', 'current_review_level', 'assigned_reviewer_id')->get();
        foreach ($documents as $document) {
            $revisionIds = DB::table('document_revisions')->where('document_id', $document->id)->pluck('id');

            $firstReviewerId = DB::table('reviews')
                ->where('review_level', 1)
                ->where(fn ($q) => $q->where('document_id', $document->id)->orWhereIn('revision_id', $revisionIds))
                ->orderBy('id')
                ->value('reviewer_id');
            $firstReviewerId ??= (int) $document->current_review_level === 1 ? $document->assigned_reviewer_id : null;

            DB::table('documents')->where('id', $document->id)->update([
                'first_review_level' => 1,
                'first_reviewer_id' => $firstReviewerId,
            ]);
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('documents', function (Blueprint $table) {
            $table->dropConstrainedForeignId('first_reviewer_id');
            $table->dropColumn('first_review_level');
        });
    }
};
