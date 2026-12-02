<?php

namespace App\Services;

use App\Models\Document;
use App\Models\DocumentType;
use App\Models\DocumentVersion;
use App\Models\Review;
use App\Models\ReviewAssignment;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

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
        $submitted = fn () => Document::where('submitter_id', $user->id);
        $decisions = fn (?string $decision = null) => Review::whereHas('assignment', fn (Builder $a) => $a->where('reviewer_id', $user->id))
            ->when($decision, fn (Builder $q) => $q->where('decision', $decision));
        $averageTat = fn () => $this->item('tat', 'Average TAT', $this->tat->averageTat(ReviewAssignment::where('reviewer_id', $user->id)), 'working days');

        return match ($user->roleName()) {
            Role::DOCUMENT_SOURCE => [[
                'title' => null,
                'items' => [
                    $this->item('submitted', 'Submitted', $submitted()->count()),
                    ...$this->statusItems($submitted()),
                    $this->item('resubmissions', 'Resubmissions', $this->resubmissions($submitted())),
                ],
            ]],
            Role::IMMEDIATE_SUPERVISOR, Role::SECTION_HEAD => [
                [
                    'title' => 'Submitted by you',
                    'items' => [$this->item('submitted', 'Submitted', $submitted()->count()), ...$this->statusItems($submitted())],
                ],
                [
                    'title' => 'Your reviews',
                    'items' => [
                        $this->item('returned', 'Returned', $decisions(Review::DECISION_RETURNED)->count()),
                        $user->hasRole(Role::IMMEDIATE_SUPERVISOR)
                            ? $this->item('forwarded', 'Forwarded', $decisions(Review::DECISION_FORWARDED)->count())
                            : $this->item('endorsed', 'Endorsed', $decisions(Review::DECISION_ENDORSED)->count()),
                        $averageTat(),
                    ],
                ],
            ],
            Role::DIVISION_CHIEF => [[
                'title' => null,
                'items' => [
                    $this->item('reviewed', 'Reviewed', $decisions()->count()),
                    $this->item('returned', 'Returned', $decisions(Review::DECISION_RETURNED)->count()),
                    $this->item('approved', 'Approved', $decisions(Review::DECISION_APPROVED)->count()),
                    $averageTat(),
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
        $waiting = ReviewAssignment::where('reviewer_id', $user->id)->whereNull('ended_at')->with('version.document')->get();

        return [[
            'title' => null,
            'items' => [
                $this->item('new', 'New', $waiting->whereNull('opened_at')->count()),
                $this->item('ongoing', 'Ongoing', $waiting->whereNotNull('opened_at')->count()),
                $this->item('pending', 'Pending', $waiting->count()),
                $this->item('overdue', 'Overdue', $waiting->filter(fn (ReviewAssignment $a) => $a->version->document->is_overdue)->count()),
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
            ->whereHas('role', fn (Builder $r) => $r->whereIn('name', [Role::IMMEDIATE_SUPERVISOR, Role::SECTION_HEAD]))
            ->with('role')
            ->withCount(['reviewAssignments as pending' => fn (Builder $q) => $q->whereNull('ended_at')])
            ->orderBy('role_id')
            ->orderBy('full_name')
            ->get()
            ->map(fn (User $u) => ['id' => $u->id, 'name' => $u->full_name, 'role' => $u->roleName(), 'pending' => $u->pending])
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

        if ($user->hasRole(Role::DIVISION_CHIEF)) {
            $assignments = ReviewAssignment::whereIn('document_version_id', DocumentVersion::whereIn('document_id', $all()->select('documents.id'))->select('id'));

            return [
                [
                    'title' => null,
                    'items' => [
                        $this->item('total', 'Documents', $all()->count()),
                        $this->item('overdue', 'Overdue', $all()->where('is_overdue', true)->count()),
                        $this->item('tat', 'Average TAT', $this->tat->averageTat($assignments), 'working days'),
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
     * The search panel's list before anything is typed: a reviewer's latest
     * reviewed documents (most recently reviewed first), otherwise the
     * latest submissions this account can see.
     *
     * @return array{title: string, documents: Collection<int, Document>}
     */
    public function recentDocuments(User $user, int $limit = 6): array
    {
        if ($user->isReviewer()) {
            $documentIds = ReviewAssignment::where('reviewer_id', $user->id)
                ->whereHas('review')
                ->with('version:id,document_id')
                ->orderByDesc('ended_at')
                ->orderByDesc('id')
                ->limit($limit * 5)
                ->get()
                ->map(fn (ReviewAssignment $a) => $a->version->document_id)
                ->unique()
                ->take($limit)
                ->values();
            $documents = Document::whereKey($documentIds)->with('documentType')->get()
                ->sortBy(fn (Document $d) => $documentIds->search($d->id))
                ->values();

            return ['title' => 'Recently reviewed', 'documents' => $documents];
        }

        return [
            'title' => $user->isSuperAdmin() ? 'Recently submitted in DocuFlow' : 'Recently submitted',
            'documents' => Document::visibleTo($user)->with('documentType')->latest('date_submitted')->limit($limit)->get(),
        ];
    }

    /**
     * Total resubmissions of these documents: each one's latest version − 1.
     */
    private function resubmissions(Builder $documents): int
    {
        return (int) DocumentVersion::whereIn('document_id', $documents->clone()->select('id'))
            ->selectRaw('document_id, max(version_number) as latest')
            ->groupBy('document_id')
            ->get()
            ->sum(fn ($row) => max((int) $row->latest - 1, 0));
    }

    /**
     * One item per status, zeros included.
     *
     * @return list<array<string, mixed>>
     */
    private function statusItems(Builder $documents): array
    {
        $counts = $documents->clone()->toBase()->reorder()->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status');

        return collect(Document::STATUSES)
            ->map(fn (string $status) => $this->item("status:{$status}", $status, (int) ($counts[$status] ?? 0)))
            ->all();
    }

    /**
     * One item per document type, zeros included.
     *
     * @return list<array<string, mixed>>
     */
    private function typeItems(Builder $documents): array
    {
        $counts = $documents->clone()->toBase()->reorder()
            ->selectRaw('document_type_id, count(*) as n')
            ->groupBy('document_type_id')
            ->pluck('n', 'document_type_id');

        return DocumentType::orderBy('id')->get()
            ->map(fn (DocumentType $type) => $this->item('type', $type->name, (int) ($counts[$type->id] ?? 0)))
            ->all();
    }

    /**
     * @return array{key: string, label: string, value: int|float|null, unit: ?string}
     */
    private function item(string $key, string $label, int|float|null $value, ?string $unit = null): array
    {
        return ['key' => $key, 'label' => $label, 'value' => $value, 'unit' => $unit];
    }
}
