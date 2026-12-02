<?php

namespace Tests\Feature;

use App\Models\AiFeedback;
use App\Models\AiKnowledge;
use App\Models\AiSetting;
use App\Models\AiSuggestion;
use App\Models\Attachment;
use App\Models\AuditLog;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\Holiday;
use App\Models\Notification;
use App\Models\Review;
use App\Models\ReviewAssignment;
use App\Models\Role;
use App\Models\User;
use App\Models\WorkingDaySetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The database matches the ERD: its 18 tables, and every relationship
 * between them.
 */
class ErdTablesTest extends TestCase
{
    use RefreshDatabase;

    private const ERD_TABLES = [
        'roles',
        'users',
        'document_types',
        'documents',
        'reference_counters',
        'document_versions',
        'attachments',
        'review_assignments',
        'reviews',
        'oic_periods',
        'notifications',
        'audit_logs',
        'ai_feedback',
        'ai_suggestions',
        'ai_knowledge',
        'ai_settings',
        'holidays',
        'working_day_settings',
    ];

    // Laravel's own tables, which are not business data.
    private const LARAVEL_TABLES = [
        'sessions',
        'cache',
        'cache_locks',
        'jobs',
        'job_batches',
        'failed_jobs',
        'migrations',
    ];

    public function test_the_database_has_exactly_the_erd_tables_and_laravels_own(): void
    {
        $tables = collect(Schema::getTables(Schema::getCurrentSchemaName()))->pluck('name')->sort()->values()->all();
        $expected = collect([...self::ERD_TABLES, ...self::LARAVEL_TABLES])->sort()->values()->all();

        $this->assertSame($expected, $tables);
    }

    public function test_the_erd_check_lists_every_table_and_marks_the_login_columns(): void
    {
        $this->artisan('docuflow:erd-check')
            ->expectsOutputToContain('login only, not in the ERD')
            ->expectsOutputToContain("18 ERD tables, plus Laravel's own: cache, cache_locks, failed_jobs, job_batches, jobs, migrations, sessions.")
            ->assertSuccessful();
    }

    public function test_one_row_in_each_erd_table_through_the_relationships(): void
    {
        $sourceRole = Role::firstWhere('name', Role::DOCUMENT_SOURCE);
        $source = $sourceRole->users()->create(['full_name' => 'Ana Reyes', 'email' => 'ana@docuflow.test']);
        $l1 = User::factory()->withRole(Role::IMMEDIATE_SUPERVISOR)->create();
        $l2 = User::factory()->withRole(Role::SECTION_HEAD)->create();
        $admin = User::factory()->withRole(Role::SUPER_ADMIN)->create(['super_admin_type' => User::SUPER_ADMIN_PRIMARY]);
        $memo = DocumentType::firstWhere('name', DocumentType::MEMO);

        $counter = $memo->referenceCounters()->create(['year' => 2026, 'last_number' => 1]);

        $document = $source->submittedDocuments()->create([
            'first_reviewer_id' => $l1->id,
            'document_type_id' => $memo->id,
            'reference_number' => 'MEMO-2026-00001',
            'first_review_level' => 1,
            'status' => Document::STATUS_PENDING_L1,
            'date_submitted' => now(),
        ]);
        $version = $document->versions()->create(['submitted_at' => now()]);
        $attachment = $version->attachments()->create([
            'kind' => Attachment::KIND_LINK,
            'link_url' => 'https://docs.google.com/document/d/abc123/edit',
            'check_result' => Attachment::CHECK_CHECKED,
        ]);

        // The Section Head reviews at Level 1 as OIC for the Immediate Supervisor.
        $assignment = $version->reviewAssignments()->create([
            'reviewer_id' => $l2->id,
            'covered_reviewer_id' => $l1->id,
            'review_level' => 1,
            'assigned_at' => now(),
        ]);
        $review = $assignment->review()->create([
            'decision' => Review::DECISION_FORWARDED,
            'official_remarks' => 'Complete and ready for Level 2.',
            'marked_for_ai' => true,
            'decided_at' => now(),
        ]);
        $assignment->update(['ended_at' => now(), 'end_reason' => ReviewAssignment::END_DECIDED, 'tat_working_days' => 0]);
        $document->update(['status' => Document::STATUS_APPROVED]);
        $oicPeriod = $l1->absences()->create(['oic_id' => $l2->id, 'reason' => 'On leave', 'start_date' => today()]);

        $notification = $source->notifications()->create([
            'document_id' => $document->id,
            'type' => Notification::TYPE_PROGRESS,
            'message' => 'MEMO-2026-00001 was forwarded to Level 2.',
            'channel' => Notification::CHANNEL_IN_SYSTEM_ONLY,
            'email_status' => Notification::EMAIL_NOT_NEEDED,
        ]);
        $auditLog = $document->auditLogs()->create([
            'actor_id' => $l2->id,
            'target_user_id' => $l1->id,
            'actor_role_id' => $l2->role_id,
            'action' => AuditLog::REVIEW_FORWARD,
            'new_values' => ['status' => Document::STATUS_PENDING_L2],
            'details' => 'Forwarded as OIC.',
        ]);

        $feedback = $version->aiFeedback()->create(['review_level' => 1, 'status' => AiFeedback::STATUS_AI_OFF]);
        $suggestion = $feedback->suggestions()->create([
            'review_id' => $review->id,
            'suggestion_text' => 'Add the budget table.',
            'response' => AiSuggestion::RESPONSE_FLAG,
        ]);
        $fromReview = $review->aiKnowledge()->create([
            'document_type_id' => $memo->id,
            'review_level' => 1,
            'entry_type' => AiKnowledge::ENTRY_MARKED_REMARK,
            'knowledge_text' => $review->official_remarks,
        ]);
        $fromSuggestion = $memo->aiKnowledge()->create([
            'source_suggestion_id' => $suggestion->id,
            'decided_by_id' => $admin->id,
            'review_level' => 1,
            'entry_type' => AiKnowledge::ENTRY_FLAGGED_SUGGESTION,
            'knowledge_text' => $suggestion->suggestion_text,
            'status' => AiKnowledge::STATUS_ACTIVE,
            'decided_at' => now(),
        ]);

        $aiSetting = new AiSetting(['is_enabled' => false]);
        $aiSetting->lastChangedBy()->associate($admin)->save();
        $holiday = new Holiday([
            'holiday_date' => '2026-12-25',
            'name' => 'Christmas Day',
            'type' => Holiday::TYPE_HOLIDAY,
            'source' => Holiday::SOURCE_ADDED,
        ]);
        $holiday->lastChangedBy()->associate($admin)->save();
        $workingDays = new WorkingDaySetting(['effective_from' => '2026-12-03', 'friday' => true, 'changed_at' => now()]);
        $workingDays->changedBy()->associate($admin)->save();

        foreach (self::ERD_TABLES as $table) {
            $this->assertGreaterThan(0, DB::table($table)->count(), "{$table} has no rows.");
        }

        // The 29 relationships read back the rows they were created through.
        $relationships = [
            'R1 users.role_id' => [$source->fresh()->role, $sourceRole],
            'R2 documents.submitter_id' => [$document->fresh()->submitter, $source],
            'R3 documents.first_reviewer_id' => [$document->fresh()->firstReviewer, $l1],
            'R4 documents.document_type_id' => [$document->fresh()->documentType, $memo],
            'R5 reference_counters.document_type_id' => [$counter->fresh()->documentType, $memo],
            'R6 document_versions.document_id' => [$version->fresh()->document, $document],
            'R7 attachments.document_version_id' => [$attachment->fresh()->version, $version],
            'R8 review_assignments.document_version_id' => [$assignment->fresh()->version, $version],
            'R9 review_assignments.reviewer_id' => [$assignment->fresh()->reviewer, $l2],
            'R10 review_assignments.covered_reviewer_id' => [$assignment->fresh()->coveredReviewer, $l1],
            'R11 reviews.review_assignment_id' => [$review->fresh()->assignment, $assignment],
            'R12 oic_periods.absent_reviewer_id' => [$oicPeriod->fresh()->absentReviewer, $l1],
            'R13 oic_periods.oic_id' => [$oicPeriod->fresh()->oic, $l2],
            'R14 notifications.receiver_id' => [$notification->fresh()->receiver, $source],
            'R15 notifications.document_id' => [$notification->fresh()->document, $document],
            'R16 audit_logs.actor_id' => [$auditLog->fresh()->actor, $l2],
            'R17 audit_logs.target_user_id' => [$auditLog->fresh()->targetUser, $l1],
            'R18 audit_logs.document_id' => [$auditLog->fresh()->document, $document],
            'R19 audit_logs.actor_role_id' => [$auditLog->fresh()->actorRole, $l2->role],
            'R20 ai_feedback.document_version_id' => [$feedback->fresh()->version, $version],
            'R21 ai_suggestions.ai_feedback_id' => [$suggestion->fresh()->feedback, $feedback],
            'R22 ai_suggestions.review_id' => [$suggestion->fresh()->review, $review],
            'R23 ai_knowledge.source_review_id' => [$fromReview->fresh()->sourceReview, $review],
            'R24 ai_knowledge.source_suggestion_id' => [$fromSuggestion->fresh()->sourceSuggestion, $suggestion],
            'R25 ai_knowledge.document_type_id' => [$fromReview->fresh()->documentType, $memo],
            'R26 ai_knowledge.decided_by_id' => [$fromSuggestion->fresh()->decidedBy, $admin],
            'R27 ai_settings.last_changed_by_id' => [$aiSetting->fresh()->lastChangedBy, $admin],
            'R28 holidays.last_changed_by_id' => [$holiday->fresh()->lastChangedBy, $admin],
            'R29 working_day_settings.changed_by_id' => [$workingDays->fresh()->changedBy, $admin],
        ];

        foreach ($relationships as $name => [$actual, $expected]) {
            $this->assertTrue($expected->is($actual), "{$name} does not read back.");
        }

        // And from the other side.
        $this->assertTrue($l1->firstReviewerOf->first()->is($document));
        $this->assertTrue($l2->reviewAssignments->first()->is($assignment));
        $this->assertTrue($l1->coveredAssignments->first()->is($assignment));
        $this->assertTrue($l2->oicPeriods->first()->is($oicPeriod));
        $this->assertTrue($review->aiSuggestions->first()->is($suggestion));
        $this->assertTrue($document->currentVersion->is($version));
    }

    public function test_the_document_values_the_screens_use_come_from_the_new_tables(): void
    {
        $source = User::factory()->create();
        $l1 = User::factory()->withRole(Role::IMMEDIATE_SUPERVISOR)->create();
        $memo = DocumentType::firstWhere('name', DocumentType::MEMO);

        $document = $source->submittedDocuments()->create([
            'first_reviewer_id' => $l1->id,
            'document_type_id' => $memo->id,
            'reference_number' => 'MEMO-2026-00008',
            'first_review_level' => 1,
            'status' => Document::STATUS_PENDING_L1,
            'date_submitted' => now(),
        ]);
        $original = $document->versions()->create(['submitted_at' => now()]);
        $original->attachments()->create([
            'kind' => Attachment::KIND_FILE,
            'file_path' => 'documents/memo.pdf',
            'file_name' => 'memo.pdf',
            'mime_type' => 'application/pdf',
            'size_bytes' => 1024,
            'content_hash' => str_repeat('a', 64),
            'check_result' => Attachment::CHECK_CHECKED,
            'duplicate_reference' => 'MEMO-2026-00007',
        ]);
        $first = $original->reviewAssignments()->create(['reviewer_id' => $l1->id, 'review_level' => 1, 'assigned_at' => now()]);

        // Waiting at Level 1, not opened yet.
        $document = $document->fresh();
        $this->assertSame(1, $document->current_review_level);
        $this->assertTrue($l1->is($document->assigned_reviewer));
        $this->assertSame('New', $document->review_state);
        $this->assertSame(0, $document->revision_count);
        $this->assertSame('Possible duplicate of MEMO-2026-00007', $document->duplicate_warning);
        $this->assertNull($document->cancelled_from);

        $first->update(['opened_at' => now()]);
        $this->assertSame('Ongoing', $document->fresh()->review_state);

        // Returned, resubmitted as version 2, then cancelled before anyone opened it.
        $first->update(['ended_at' => now(), 'end_reason' => ReviewAssignment::END_DECIDED]);
        $resubmission = $document->versions()->create(['version_number' => 2, 'change_note' => 'Fixed the totals.', 'submitted_at' => now()]);
        $resubmission->reviewAssignments()->create([
            'reviewer_id' => $l1->id,
            'review_level' => 1,
            'assigned_at' => now(),
            'ended_at' => now(),
            'end_reason' => ReviewAssignment::END_CANCELLED,
        ]);
        $document->update(['status' => Document::STATUS_CANCELLED]);

        $document = $document->fresh();
        $this->assertNull($document->current_review_level);
        $this->assertNull($document->assigned_reviewer);
        $this->assertNull($document->review_state);
        $this->assertSame(1, $document->revision_count);
        $this->assertNull($document->duplicate_warning);
        $this->assertSame(Document::CANCELLED_FROM_RESUBMISSION, $document->cancelled_from);

        // Correcting it: version 2 attempt 2 replaces version 2 attempt 1.
        $resubmission->update(['replaced_at' => now()]);
        $corrected = $document->versions()->create(['version_number' => 2, 'attempt_number' => 2, 'submitted_at' => now()]);
        $open = $corrected->reviewAssignments()->create(['reviewer_id' => $l1->id, 'review_level' => 1, 'assigned_at' => now()]);
        $document->update(['status' => Document::STATUS_PENDING_L1]);

        $document = $document->fresh();
        $this->assertTrue($corrected->is($document->currentVersion));
        $this->assertTrue($open->is($document->openAssignment));
        $this->assertSame(1, $document->revision_count);
        $this->assertNull($document->cancelled_from);
    }
}
