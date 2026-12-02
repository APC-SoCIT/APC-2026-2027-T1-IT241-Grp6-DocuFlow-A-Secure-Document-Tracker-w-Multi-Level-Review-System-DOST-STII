<?php

namespace App\Http\Controllers;

use App\Models\AiKnowledge;
use App\Models\AiSuggestion;
use App\Models\DocumentType;
use App\Models\Role;
use App\Services\AiSettingsService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * UC-03.6 and UC-03.7: AI Settings (Super Admin). Pending Review, Knowledge
 * Base, and Configuration.
 */
class AiSettingsController extends Controller
{
    private const SOURCES = [
        AiKnowledge::ENTRY_MARKED_REMARK => 'Remark',
        AiKnowledge::ENTRY_MODIFIED_SUGGESTION => 'Modified suggestion',
        AiKnowledge::ENTRY_FLAGGED_SUGGESTION => 'Flag',
    ];

    public function __construct(private AiSettingsService $ai) {}

    public function index(): Response
    {
        $entries = AiKnowledge::with([
            'documentType:id,name',
            'decidedBy:id,full_name',
            'sourceReview.assignment.reviewer:id,full_name',
            'sourceSuggestion.review.assignment.reviewer:id,full_name',
        ])->whereIn('status', [AiKnowledge::STATUS_PENDING, AiKnowledge::STATUS_ACTIVE, AiKnowledge::STATUS_DISABLED])
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        $settings = $this->ai->settings()->load('lastChangedBy:id,full_name');
        $types = DocumentType::where('name', '!=', DocumentType::OTHER)->orderBy('id')->get();
        $responses = AiSuggestion::query()
            ->join('ai_feedback', 'ai_feedback.id', '=', 'ai_suggestions.ai_feedback_id')
            ->join('document_versions', 'document_versions.id', '=', 'ai_feedback.document_version_id')
            ->join('documents', 'documents.id', '=', 'document_versions.document_id')
            ->whereNotNull('ai_suggestions.response')
            ->selectRaw('documents.document_type_id as type_id, ai_suggestions.response, count(*) as n')
            ->groupBy('documents.document_type_id', 'ai_suggestions.response')
            ->get();

        return Inertia::render('Admin/AiSettings', [
            // No reference number or link: entries are about the remarks only.
            'pending' => $entries->where('status', AiKnowledge::STATUS_PENDING)->map(fn (AiKnowledge $e) => $this->row($e))->values(),
            'knowledge' => $entries->where('status', '!=', AiKnowledge::STATUS_PENDING)->map(fn (AiKnowledge $e) => $this->row($e))->values(),
            'documentTypes' => DocumentType::orderBy('id')->pluck('name'),
            'entryTypes' => array_keys(self::SOURCES),
            'settings' => [
                'is_enabled' => $settings->is_enabled,
                'last_changed_by' => $settings->lastChangedBy?->full_name,
                'updated_at' => $settings->updated_at,
                'types' => $types->map(fn (DocumentType $t) => ['id' => $t->id, 'name' => $t->name, 'enabled' => $t->ai_feedback_enabled])->values(),
            ],
            'summary' => $types->map(fn (DocumentType $t) => [
                'name' => $t->name,
                ...collect([AiSuggestion::RESPONSE_ACCEPT => 'accepted', AiSuggestion::RESPONSE_MODIFY => 'modified', AiSuggestion::RESPONSE_DISREGARD => 'disregarded', AiSuggestion::RESPONSE_FLAG => 'flagged'])
                    ->mapWithKeys(fn (string $key, string $response) => [$key => (int) ($responses->where('type_id', $t->id)->firstWhere('response', $response)?->n ?? 0)])
                    ->all(),
            ])->values(),
        ]);
    }

    public function approve(Request $request, AiKnowledge $knowledge): RedirectResponse
    {
        $text = $request->validate(['knowledge_text' => ['nullable', 'string', 'max:5000']])['knowledge_text'] ?? null;
        $this->ai->approve($request->user(), $knowledge, $text);

        return back()->with('success', 'Entry approved. It will be used starting with the next submission or resubmission.');
    }

    public function reject(Request $request, AiKnowledge $knowledge): RedirectResponse
    {
        $this->ai->reject($request->user(), $knowledge);

        return back()->with('success', 'Entry rejected.');
    }

    public function update(Request $request, AiKnowledge $knowledge): RedirectResponse
    {
        $text = $request->validate(['knowledge_text' => ['required', 'string', 'max:5000']], [
            'knowledge_text.required' => 'The entry text cannot be empty.',
        ])['knowledge_text'];
        $this->ai->edit($request->user(), $knowledge, $text);

        return back()->with('success', 'Entry updated.');
    }

    public function disable(Request $request, AiKnowledge $knowledge): RedirectResponse
    {
        $this->ai->setActive($request->user(), $knowledge, false);

        return back()->with('success', 'Entry disabled.');
    }

    public function enable(Request $request, AiKnowledge $knowledge): RedirectResponse
    {
        $this->ai->setActive($request->user(), $knowledge, true);

        return back()->with('success', 'Entry enabled.');
    }

    public function saveTypes(Request $request): RedirectResponse
    {
        $ids = $request->validate(['types' => ['array'], 'types.*' => ['integer']])['types'] ?? [];
        $this->ai->saveTypes($request->user(), array_map('intval', $ids));

        return back()->with('success', 'Saved.');
    }

    public function turnOff(Request $request): RedirectResponse
    {
        $this->ai->turnOff($request->user());

        return back()->with('success', 'The AI Assistant is off.');
    }

    public function turnOn(Request $request): RedirectResponse
    {
        $this->ai->turnOn($request->user());

        return back()->with('success', 'The AI Assistant is on.');
    }

    /**
     * @return array<string, mixed>
     */
    private function row(AiKnowledge $entry): array
    {
        $reviewer = $entry->sourceReview?->assignment?->reviewer ?? $entry->sourceSuggestion?->review?->assignment?->reviewer;

        return [
            'id' => $entry->id,
            'entry_type' => $entry->entry_type,
            'source' => self::SOURCES[$entry->entry_type] ?? $entry->entry_type,
            'text' => $entry->knowledge_text,
            'original' => $entry->sourceSuggestion?->suggestion_text,
            'modified' => $entry->sourceSuggestion?->modified_text,
            'document_type' => $entry->documentType->name,
            'reviewer' => $reviewer?->full_name,
            'review_level' => $entry->review_level,
            'level_label' => Role::LABELS[array_search($entry->review_level, Role::REVIEW_LEVELS, true)] ?? "Level {$entry->review_level}",
            'created_at' => $entry->created_at,
            'decided_at' => $entry->decided_at,
            'decided_by' => $entry->decidedBy?->full_name,
            'status' => $entry->status,
        ];
    }
}
