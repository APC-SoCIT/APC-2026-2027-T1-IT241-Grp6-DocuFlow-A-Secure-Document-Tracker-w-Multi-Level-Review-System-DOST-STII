<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The migration that adds first_review_level and first_reviewer_id records
 * where existing documents started: all at Level 1, with their first L1.
 *
 * Uses DatabaseMigrations, not RefreshDatabase: on SQLite, adding a foreign
 * key rebuilds the documents table, and inside RefreshDatabase's
 * transaction SQLite can't switch foreign keys off for that, so the rebuild
 * would cascade-delete the reviews this test sets up. A real `migrate`
 * keeps them.
 */
class AddFirstReviewMigrationTest extends TestCase
{
    use DatabaseMigrations;

    public function test_existing_documents_started_at_level_1_with_their_first_l1(): void
    {
        $this->seed();
        $source = User::where('email', 'source@docuflow.test')->firstOrFail();
        $l1 = User::where('email', 'l1@docuflow.test')->firstOrFail();
        $l1b = User::where('email', 'l1b@docuflow.test')->firstOrFail();
        $l2 = User::where('email', 'l2@docuflow.test')->firstOrFail();

        $migration = require database_path('migrations/2026_11_22_000003_add_first_review_to_documents_table.php');
        $migration->down();
        $this->assertFalse(Schema::hasColumn('documents', 'first_reviewer_id'));

        $insert = fn (string $ref, array $columns) => DB::table('documents')->insertGetId([
            'reference_number' => $ref,
            'document_type' => 'Memo',
            'status' => Document::STATUS_PENDING_L1,
            'current_review_level' => 1,
            'submitted_by' => $source->id,
            ...$columns,
        ]);
        // Still waiting for its L1.
        $waiting = $insert('MEMO-2026-00001', ['assigned_reviewer_id' => $l1->id]);
        // Returned by Carlo, resubmitted, then forwarded by him: now at Level 2.
        $forwarded = $insert('MEMO-2026-00002', [
            'status' => Document::STATUS_PENDING_L2,
            'current_review_level' => 2,
            'assigned_reviewer_id' => $l2->id,
        ]);
        $revision = DB::table('document_revisions')->insertGetId([
            'document_id' => $forwarded,
            'revision_number' => 1,
            'change_note' => 'Fixed.',
            'submitted_by' => $source->id,
        ]);
        $review = ['reviewer_id' => $l1b->id, 'review_level' => 1, 'remarks' => 'Reviewed.', 'tat_days' => 1];
        DB::table('reviews')->insert([...$review, 'document_id' => $forwarded, 'action' => 'return']);
        DB::table('reviews')->insert([...$review, 'revision_id' => $revision, 'document_id' => null, 'action' => 'forward']);

        $migration->up();

        $first = fn (int $id) => (array) DB::table('documents')->where('id', $id)->first(['first_review_level', 'first_reviewer_id']);
        $this->assertEquals(['first_review_level' => 1, 'first_reviewer_id' => $l1->id], $first($waiting));
        $this->assertEquals(['first_review_level' => 1, 'first_reviewer_id' => $l1b->id], $first($forwarded));
        $this->assertSame(2, DB::table('reviews')->count(), 'no reviews are lost');

        // It rolls back too (and is run again, for the rollback after the test).
        $migration->down();
        $this->assertFalse(Schema::hasColumn('documents', 'first_review_level'));
        $this->assertSame(2, DB::table('documents')->count());
        $migration->up();
    }
}
