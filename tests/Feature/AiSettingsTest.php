<?php

namespace Tests\Feature;

use App\Models\AiKnowledge;
use App\Models\AiSetting;
use App\Models\AuditLog;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\Review;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * UC-03.6 and UC-03.7: AI Settings, with no AI Assistant behind it yet.
 */
class AiSettingsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $source;

    private User $l1;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed();

        $this->admin = User::where('email', 'superadmin@docuflow.test')->firstOrFail();
        $this->source = User::where('email', 'source@docuflow.test')->firstOrFail();
        $this->l1 = User::where('email', 'l1@docuflow.test')->firstOrFail();
    }

    private function submit(string $type = 'Memo', array $extra = []): Document
    {
        $this->actingAs($this->source)->post(route('documents.store'), [
            'document_type' => $type,
            'source_type' => 'link',
            'links' => ['https://docs.google.com/document/d/'.Str::random(12).'/edit'],
            'first_reviewer_id' => $this->l1->id,
            ...$extra,
        ])->assertSessionHasNoErrors();

        return Document::latest('id')->firstOrFail();
    }

    /** A Memo returned with remarks marked for AI knowledge. */
    private function markedEntry(string $remarks = 'Always cite the data source.'): AiKnowledge
    {
        $document = $this->submit();
        $this->actingAs($this->l1)->post(route('reviews.store', $document), [
            'action' => 'return', 'remarks' => $remarks, 'mark_for_ai' => true,
        ])->assertSessionHasNoErrors();

        return AiKnowledge::latest('id')->firstOrFail();
    }

    public function test_marked_remarks_on_a_memo_review_show_up_in_pending_review(): void
    {
        $document = $this->submit();
        $this->actingAs($this->l1)->get(route('documents.show', $document))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('review.canMarkForAi', true));

        $entry = $this->markedEntry();
        $this->assertTrue(Review::latest('id')->first()->marked_for_ai);
        $this->assertSame(
            [AiKnowledge::ENTRY_MARKED_REMARK, AiKnowledge::STATUS_PENDING, 1, 'Memo', 'Always cite the data source.'],
            [$entry->entry_type, $entry->status, $entry->review_level, $entry->documentType->name, $entry->knowledge_text],
        );

        $this->actingAs($this->admin)->get(route('ai-settings.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Admin/AiSettings')
                ->has('pending', 1)
                ->where('pending.0.reviewer', $this->l1->full_name)
                ->where('pending.0.document_type', 'Memo')
                ->missing('pending.0.reference_number')
                ->has('knowledge', 0));
    }

    public function test_on_an_other_document_remarks_cannot_be_marked(): void
    {
        $document = $this->submit('Other', ['document_type_other' => 'Inventory']);
        $this->actingAs($this->l1)->get(route('documents.show', $document))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('review.canMarkForAi', false));

        $this->actingAs($this->l1)->post(route('reviews.store', $document), ['action' => 'return', 'remarks' => 'Fix it.', 'mark_for_ai' => true])
            ->assertSessionHasNoErrors();
        $this->assertFalse(Review::sole()->marked_for_ai);
        $this->assertSame(0, AiKnowledge::count());
    }

    public function test_approve_edit_reject_disable_and_enable_are_recorded(): void
    {
        $plain = $this->markedEntry('First remark.');
        $edited = $this->markedEntry('Second remark.');
        $rejected = $this->markedEntry('Third remark.');

        $this->actingAs($this->admin)->post(route('ai-knowledge.approve', $plain))
            ->assertSessionHas('success', 'Entry approved. It will be used starting with the next submission or resubmission.');
        $this->actingAs($this->admin)->post(route('ai-knowledge.approve', $edited), ['knowledge_text' => ''])
            ->assertSessionHas('success'); // empty = not edited
        $this->assertSame('Second remark.', $edited->fresh()->knowledge_text);

        $other = $this->markedEntry('Fourth remark.');
        $this->actingAs($this->admin)->post(route('ai-knowledge.approve', $other), ['knowledge_text' => 'Fourth remark, clearer.'])->assertSessionHasNoErrors();
        $this->assertSame([AiKnowledge::STATUS_ACTIVE, 'Fourth remark, clearer.', $this->admin->id], [$other->fresh()->status, $other->fresh()->knowledge_text, $other->fresh()->decided_by_id]);
        $approval = AuditLog::where('action', AuditLog::AI_KNOWLEDGE_APPROVED)->latest('id')->first();
        $this->assertSame('Fourth remark.', $approval->old_values['knowledge_text'], 'the original text is kept');

        $this->actingAs($this->admin)->post(route('ai-knowledge.reject', $rejected))->assertSessionHas('success', 'Entry rejected.');
        $this->assertSame(AiKnowledge::STATUS_REJECTED, $rejected->fresh()->status);

        $this->actingAs($this->admin)->put(route('ai-knowledge.update', $plain), ['knowledge_text' => ''])
            ->assertSessionHasErrors(['knowledge_text' => 'The entry text cannot be empty.']);
        $this->actingAs($this->admin)->put(route('ai-knowledge.update', $plain), ['knowledge_text' => 'First remark, edited.'])->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->post(route('ai-knowledge.disable', $plain))->assertSessionHas('success', 'Entry disabled.');
        $this->assertSame(AiKnowledge::STATUS_DISABLED, $plain->fresh()->status);
        $this->actingAs($this->admin)->post(route('ai-knowledge.enable', $plain))->assertSessionHas('success', 'Entry enabled.');
        $this->assertSame([AiKnowledge::STATUS_ACTIVE, 'First remark, edited.'], [$plain->fresh()->status, $plain->fresh()->knowledge_text]);

        // A rejected entry can't be approved afterwards.
        $this->actingAs($this->admin)->post(route('ai-knowledge.approve', $rejected))->assertSessionHasErrors('knowledge_text');

        foreach ([AuditLog::AI_KNOWLEDGE_APPROVED, AuditLog::AI_KNOWLEDGE_REJECTED, AuditLog::AI_KNOWLEDGE_EDITED, AuditLog::AI_KNOWLEDGE_DISABLED, AuditLog::AI_KNOWLEDGE_ENABLED] as $action) {
            $this->assertTrue(AuditLog::where('action', $action)->where('actor_id', $this->admin->id)->exists(), $action);
        }
        $this->actingAs($this->admin)->get(route('audit-trail.index', ['action' => AuditLog::AI_KNOWLEDGE_DISABLED]))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('records.data.0.action', 'Disabled an AI knowledge entry'));

        $this->actingAs($this->admin)->get(route('ai-settings.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->has('pending', 0)->has('knowledge', 3));
    }

    public function test_turn_on_says_it_cannot_be_reached_and_stays_off(): void
    {
        config(['docuflow.ai_url' => null]);
        $this->actingAs($this->admin)->post(route('ai-settings.turn-on'))
            ->assertSessionHasErrors(['ai' => 'The AI Assistant cannot be reached. Please try again later.']);
        $this->assertFalse(AiSetting::sole()->is_enabled);

        Http::fake(['ai.example.test/*' => Http::response('', 503)]);
        config(['docuflow.ai_url' => 'http://ai.example.test/health']);
        $this->actingAs($this->admin)->post(route('ai-settings.turn-on'))->assertSessionHasErrors('ai');
        $this->assertFalse(AiSetting::sole()->is_enabled);
        $this->assertSame(0, AuditLog::where('action', AuditLog::AI_SETTINGS_CHANGED)->count());
    }

    public function test_turn_on_and_off_when_it_answers(): void
    {
        Http::fake(['ai.example.test/*' => Http::response('ok', 200)]);
        config(['docuflow.ai_url' => 'http://ai.example.test/health']);

        $this->actingAs($this->admin)->post(route('ai-settings.turn-on'))->assertSessionHasNoErrors();
        $this->assertTrue(AiSetting::sole()->is_enabled);
        $this->actingAs($this->admin)->post(route('ai-settings.turn-off'))->assertSessionHas('success', 'The AI Assistant is off.');
        $setting = AiSetting::sole();
        $this->assertFalse($setting->is_enabled);
        $this->assertSame($this->admin->id, $setting->last_changed_by_id);
        $this->assertNotNull($setting->updated_at);
        $this->assertSame(2, AuditLog::where('action', AuditLog::AI_SETTINGS_CHANGED)->count());
    }

    public function test_document_types_for_ai_feedback(): void
    {
        $memo = DocumentType::where('name', 'Memo')->firstOrFail();
        $report = DocumentType::where('name', 'Report')->firstOrFail();

        $this->actingAs($this->admin)->get(route('ai-settings.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('settings.types', 5)
                ->where('settings.types', fn ($types) => ! collect($types)->pluck('name')->contains('Other'))
                ->where('summary.0', ['name' => 'Report', 'accepted' => 0, 'modified' => 0, 'disregarded' => 0, 'flagged' => 0]));

        $this->actingAs($this->admin)->post(route('ai-settings.types'), ['types' => [$memo->id, $report->id]])->assertSessionHasNoErrors();
        $this->assertSame(['Report', 'Memo'], DocumentType::where('ai_feedback_enabled', true)->orderBy('id')->pluck('name')->all());

        // While the AI Assistant is on, at least one type stays checked.
        AiSetting::sole()->update(['is_enabled' => true]);
        $this->actingAs($this->admin)->post(route('ai-settings.types'), ['types' => []])
            ->assertSessionHasErrors(['types' => 'While the AI Assistant is on, choose at least one document type.']);
        $this->assertSame(2, DocumentType::where('ai_feedback_enabled', true)->count());
    }
}
