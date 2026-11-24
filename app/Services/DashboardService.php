<?php

namespace App\Services;

use App\Models\Document;
use App\Models\DocumentRevision;
use App\Models\Review;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * The summary numbers on My documents, the Review queue and All Documents.
 * Every count query lives here, not in the controllers.
 *
 * Each summary is a list of groups: ['title' => ?string, 'items' => [item]],
 * an item being ['key' => string, 'label' => string, 'value' => int|float|null,
 * 'unit' => ?string]. The key tells the page which icon to show.
 */
class DashboardService
{
    private const PENDING = [Document::STATUS_PENDING_L1, Document::STATUS_PENDING_L2, Document::STATUS_PENDING_L3];

    public function __construct(private TatService $tat) {}

    /**
     * My documents. Document Source: what they submitted, by status, and how
     * often they resubmitted. L1/L2: what they submitted, by status, and
     * their reviews (returned, forwarded or endorsed, Average TAT). L3: their
     * reviews (reviewed, returned, approved, Average TAT).
     *
     * @return list<array{title: ?string, items: list<array<string, mixed>>}>
     */
    public function myDocuments(User $user): array
    {
        $submitted = fn () => Document::where('submitted_by', $user->id);
        $reviews = fn () => Review::where('reviewer_id', $user->id);

        return match ($user->role) {
            User::ROLE_DOCUMENT_SOURCE => [[
                'title' => null,
                'items' => [
                    $this->item('submitted', 'Submitted', $submitted()->count()),
                    ...$this->statusItems($submitted()),
                    $this->item('resubmissions', 'Resubmissions', DocumentRevision::whereIn('document_id', $submitted()->select('id'))->count()),
                ],
            ]],
            User::ROLE_L1, User::ROLE_L2 => [
                [
                    'title' => 'Submitted by you',
                    'items' => [$this->item('submitted', 'Submitted', $submitted()->count()), ...$this->statusItems($submitted())],
                ],
                [
                    'title' => 'Your reviews',
                    'items' => [
                        $this->item('returned', 'Returned', $reviews()->where('action', Review::ACTION_RETURN)->count()),
                        $user->role === User::ROLE_L1
                            ? $this->item('forwarded', 'Forwarded', $reviews()->where('action', Review::ACTION_FORWARD)->count())
                            : $this->item('endorsed', 'Endorsed', $reviews()->where('action', Review::ACTION_ENDORSE)->count()),
                        $this->averageTatItem($reviews()),
                    ],
                ],
            ],
            User::ROLE_L3 => [[
                'title' => null,
                'items' => [
                    $this->item('reviewed', 'Reviewed', $reviews()->count()),
                    $this->item('returned', 'Returned', $reviews()->where('action', Review::ACTION_RETURN)->count()),
                    $this->item('approved', 'Approved', $reviews()->where('action', Review::ACTION_APPROVE)->count()),
                    $this->averageTatItem($reviews()),
                ],
            ]],
            default => [],
        };
    }

    /**
     * Review queue: what waits for this reviewer. Pending = New + Ongoing.
     *
     * @return list<array{title: ?string, items: list<array<string, mixed>>}>
     */
    public function reviewQueue(User $user): array
    {
        $waiting = Document::where('assigned_reviewer_id', $user->id)->whereIn('status', self::PENDING)->get();

        return [[
            'title' => null,
            'items' => [
                $this->item('new', 'New', $waiting->where('review_state', Document::REVIEW_STATE_NEW)->count()),
                $this->item('ongoing', 'Ongoing', $waiting->where('review_state', Document::REVIEW_STATE_ONGOING)->count()),
                $this->item('pending', 'Pending', $waiting->count()),
                $this->item('overdue', 'Overdue', $waiting->filter(fn (Document $d) => $this->tat->isOverdue($d))->count()),
            ],
        ]];
    }

    /**
     * For the Division Chief: how many reviews each active Immediate
     * Supervisor (L1) and Section Head (L2) has waiting.
     *
     * @return list<array{id: int, name: string, role: string, pending: int}>
     */
    public function workload(): array
    {
        return User::active()
            ->whereIn('role', [User::ROLE_L1, User::ROLE_L2])
            ->withCount(['assignedDocuments as pending' => fn (Builder $q) => $q->whereIn('status', self::PENDING)])
            ->orderBy('role')
            ->orderBy('name')
            ->get()
            ->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name, 'role' => $u->role, 'pending' => $u->pending])
            ->all();
    }

    /**
     * All Documents, over every document that matches the filters. The
     * Division Chief sees counts per status, approved per type, overdue and
     * the Average TAT of all reviewers; the Super Admin counts per status and
     * per type.
     *
     * @return list<array{title: ?string, items: list<array<string, mixed>>}>
     */
    public function allDocuments(User $user, Builder $documents): array
    {
        $all = fn () => $documents->clone();

        if ($user->role === User::ROLE_L3) {
            $overdue = $all()->whereIn('status', self::PENDING)->get()
                ->filter(fn (Document $d) => $this->tat->isOverdue($d))->count();

            return [
                [
                    'title' => null,
                    'items' => [
                        $this->item('total', 'Documents', $all()->count()),
                        $this->item('overdue', 'Overdue', $overdue),
                        $this->averageTatItem(Review::where(fn (Builder $q) => $q
                            ->whereIn('document_id', $all()->select('id'))
                            ->orWhereIn('revision_id', DocumentRevision::whereIn('document_id', $all()->select('id'))->select('id')))),
                    ],
                ],
                ['title' => 'By status', 'items' => $this->statusItems($all())],
                ['title' => 'Approved, by type', 'items' => $this->typeItems($all()->where('status', Document::STATUS_APPROVED))],
            ];
        }

        return [
            ['title' => null, 'items' => [$this->item('total', 'Documents', $all()->count())]],
            ['title' => 'By status', 'items' => $this->statusItems($all())],
            ['title' => 'By type', 'items' => $this->typeItems($all())],
        ];
    }

    /**
     * The search panel's list before anything is typed: a Document Source's
     * latest submissions, a reviewer's latest reviewed documents (most
     * recently reviewed first), or the Super Admin's latest submissions in
     * DocuFlow.
     *
     * @return array{title: string, documents: \Illuminate\Support\Collection<int, Document>}
     */
    public function recentDocuments(User $user, int $limit = 6): array
    {
        if ($user->isReviewer()) {
            // Each review is of the original (document_id) or of a revision.
            $documentIds = Review::where('reviewer_id', $user->id)
                ->with('revision:id,document_id')
                ->orderByDesc('id')
                ->limit($limit * 5)
                ->get()
                ->map(fn (Review $review) => $review->document_id ?? $review->revision?->document_id)
                ->filter()
                ->unique()
                ->take($limit)
                ->values();
            $documents = Document::whereKey($documentIds)->get()->sortBy(fn (Document $d) => $documentIds->search($d->id))->values();

            return ['title' => 'Recently reviewed', 'documents' => $documents];
        }

        return [
            'title' => $user->isSuperAdmin() ? 'Recently submitted in DocuFlow' : 'Recently submitted',
            'documents' => Document::visibleTo($user)->latest('submitted_at')->limit($limit)->get(),
        ];
    }

    /**
     * One item per status, zeros included.
     *
     * @return list<array<string, mixed>>
     */
    private function statusItems(Builder $documents): array
    {
        $counts = $documents->clone()->toBase()->reorder()->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status');

        return collect(Document::STATUS_LABELS)
            ->map(fn (string $label, string $status) => $this->item("status:{$status}", $label, (int) ($counts[$status] ?? 0)))
            ->values()
            ->all();
    }

    /**
     * One item per document type, zeros included.
     *
     * @return list<array<string, mixed>>
     */
    private function typeItems(Builder $documents): array
    {
        $counts = $documents->clone()->toBase()->reorder()->selectRaw('document_type, count(*) as n')->groupBy('document_type')->pluck('n', 'document_type');

        return collect(Document::TYPES)
            ->map(fn (string $type) => $this->item('type', $type, (int) ($counts[$type] ?? 0)))
            ->all();
    }

    /**
     * The average of the reviews' TAT (working days), to one decimal; null
     * when there are none.
     */
    private function averageTatItem(Builder $reviews): array
    {
        $average = $reviews->clone()->whereNotNull('tat_days')->avg('tat_days');

        return $this->item('tat', 'Average TAT', $average === null ? null : round((float) $average, 1), 'working days');
    }

    /**
     * @return array{key: string, label: string, value: int|float|null, unit: ?string}
     */
    private function item(string $key, string $label, int|float|null $value, ?string $unit = null): array
    {
        return ['key' => $key, 'label' => $label, 'value' => $value, 'unit' => $unit];
    }
}
