import HistoryDialog from '@/Components/HistoryDialog';
import { Card, CardHeader, CardTitle } from '@/Components/ui/card';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/Components/ui/tabs';
import { formatDate, formatDateTime } from '@/lib/format';
import { cn } from '@/lib/utils';
import { CheckIcon, ChevronsRightIcon, FileTextIcon, InfoIcon, Undo2Icon } from 'lucide-react';
import { useState } from 'react';

const ACTIONS = {
    Returned: { label: 'Returned', icon: Undo2Icon, className: 'bg-status-returned-bg text-status-returned' },
    Forwarded: { label: 'Forwarded', icon: ChevronsRightIcon, className: 'bg-muted text-foreground' },
    Endorsed: { label: 'Endorsed', icon: ChevronsRightIcon, className: 'bg-muted text-foreground' },
    Approved: { label: 'Approved', icon: CheckIcon, className: 'bg-status-approved-bg text-status-approved' },
};

function days(n) {
    return n === null || n === undefined ? null : `${n} ${n === 1 ? 'working day' : 'working days'}`;
}

// What a review was of: the original submission, or a revision (null = original).
function reviewedLabel(revisionNumber) {
    return revisionNumber ? `Revision ${revisionNumber}` : 'Original submission';
}

// One row of the timeline; the whole row opens the full record.
function Entry({ icon: Icon, iconClassName, title, meta, date, text, onClick }) {
    return (
        <li className="relative">
            <button
                type="button"
                onClick={onClick}
                className="flex w-full gap-3 rounded-lg px-2 py-2.5 text-left transition-colors hover:bg-muted/60 focus-visible:bg-muted/60 focus-visible:outline-none"
            >
                <span className={cn('mt-0.5 flex size-6 shrink-0 items-center justify-center rounded-full', iconClassName)}>
                    <Icon aria-hidden="true" className="size-3.5" />
                </span>
                <span className="min-w-0 flex-1">
                    <span className="flex items-baseline justify-between gap-2">
                        <span className="truncate text-[13px] font-medium">{title}</span>
                        <span className="shrink-0 text-xs text-muted-foreground tabular-nums">{date}</span>
                    </span>
                    <span className="block truncate text-xs text-muted-foreground">{meta}</span>
                    {text && <span className="mt-1 line-clamp-2 block text-[13px] text-foreground/90">{text}</span>}
                </span>
            </button>
        </li>
    );
}

// A reviewer's action and official remarks.
function ReviewEntry({ review: r, view }) {
    const action = ACTIONS[r.action] ?? { label: r.action, icon: FileTextIcon, className: 'bg-muted' };
    return (
        <Entry
            icon={action.icon}
            iconClassName={action.className}
            title={`${action.label} at Level ${r.review_level}`}
            meta={`${r.reviewer} · ${reviewedLabel(r.revision_number)}${r.tat_days !== null && r.tat_days !== undefined ? ` · TAT ${days(r.tat_days)}` : ''}`}
            date={formatDate(r.reviewed_at)}
            text={r.remarks}
            onClick={() =>
                view({
                    title: `${action.label} at Level ${r.review_level}`,
                    subtitle: `${r.reviewer} · ${formatDateTime(r.reviewed_at)}`,
                    facts: [
                        ['Reviewed', reviewedLabel(r.revision_number)],
                        ['Review level', `Level ${r.review_level}`],
                        ['Action', action.label],
                        ['Reviewer', r.reviewer],
                        ['TAT', days(r.tat_days)],
                    ],
                    notes: [['Official remarks', r.remarks]],
                })
            }
        />
    );
}

// Something the system recorded: a cancellation (with its reason), a changed
// reference number, a corrected submission, or changes marked completed.
function SystemEntry({ record, view }) {
    return (
        <Entry
            icon={InfoIcon}
            iconClassName="bg-muted text-muted-foreground"
            title={record.title}
            meta={`System${record.by ? ` · ${record.by}` : ''}`}
            date={formatDate(record.at)}
            text={record.note}
            onClick={() =>
                view({
                    title: record.title,
                    subtitle: `System · ${formatDateTime(record.at)}`,
                    facts: [
                        ['Recorded by', 'System'],
                        ['By', record.by],
                        ['Date', formatDate(record.at)],
                    ],
                    notes: record.noteLabel ? [[record.noteLabel, record.note]] : [],
                })
            }
        />
    );
}

/**
 * Review remarks history (with system records) and revision history (read-only), as a compact
 * timeline in the right column. Each entry opens its full record. The
 * original submission is the document itself, listed below its revisions.
 */
export default function DocumentHistory({ document, revisions, reviews, systemRecords = [], originalAttachments, onShowInPreview }) {
    // Reviewers' remarks and system records together, newest first.
    // Records saved in the same second (e.g. a reference number change and
    // the corrected submission) keep the order they were saved in.
    const timeline = [
        ...reviews.map((review) => ({ kind: 'review', at: review.reviewed_at, order: review.id, review })),
        ...systemRecords.map((record) => ({ kind: 'system', at: record.at, order: record.id, record })),
    ].sort((a, b) => new Date(b.at) - new Date(a.at) || b.order - a.order);

    // The last opened record stays set while the dialog animates closed.
    const [dialog, setDialog] = useState(null); // see HistoryDialog's `record`
    const [dialogOpen, setDialogOpen] = useState(false);
    const view = (record) => {
        setDialog(record);
        setDialogOpen(true);
    };

    return (
        <Card className="gap-3 pb-2">
            <Tabs defaultValue={timeline.length > 0 ? 'reviews' : 'revisions'} className="gap-3">
                <CardHeader className="flex items-center justify-between gap-2">
                    <CardTitle className="text-sm font-semibold">History</CardTitle>
                    <TabsList className="h-7">
                        <TabsTrigger value="reviews" className="px-2 text-xs">
                            Review remarks
                            <span className="text-muted-foreground tabular-nums">{timeline.length}</span>
                        </TabsTrigger>
                        <TabsTrigger value="revisions" className="px-2 text-xs">
                            Revisions
                            <span className="text-muted-foreground tabular-nums">{revisions.length}</span>
                        </TabsTrigger>
                    </TabsList>
                </CardHeader>

                <TabsContent value="reviews" className="px-2">
                    {timeline.length === 0 ? (
                        <p className="px-2 py-6 text-center text-[13px] text-muted-foreground">No reviews yet.</p>
                    ) : (
                        <ol>
                            {timeline.map((item) =>
                                item.kind === 'system' ? (
                                    <SystemEntry key={`system-${item.record.id}`} record={item.record} view={view} />
                                ) : (
                                    <ReviewEntry key={`review-${item.review.id}`} review={item.review} view={view} />
                                ),
                            )}
                        </ol>
                    )}
                </TabsContent>

                <TabsContent value="revisions" className="px-2">
                    <ol>
                        {[...revisions].reverse().map((r) => (
                            <Entry
                                key={r.id}
                                icon={FileTextIcon}
                                iconClassName="bg-muted text-muted-foreground"
                                title={`Revision ${r.revision_number}`}
                                meta={`Resubmitted by ${r.submitted_by}`}
                                date={formatDate(r.submitted_at)}
                                text={r.change_note}
                                onClick={() =>
                                    view({
                                        title: `Revision ${r.revision_number}`,
                                        subtitle: `Resubmitted by ${r.submitted_by} · ${formatDateTime(r.submitted_at)}`,
                                        facts: [
                                            ['Revision', r.revision_number],
                                            ['Resubmitted', formatDate(r.submitted_at)],
                                            ['Resubmitted by', r.submitted_by],
                                        ],
                                        notes: [['Change note', r.change_note]],
                                        submission: {
                                            key: `revision-${r.revision_number}`,
                                            label: `Revision ${r.revision_number}`,
                                            attachments: r.attachments,
                                        },
                                    })
                                }
                            />
                        ))}
                        <Entry
                            icon={FileTextIcon}
                            iconClassName="bg-muted text-muted-foreground"
                            title="Original submission"
                            meta={`Submitted by ${document.submitted_by}`}
                            date={formatDate(document.submitted_at)}
                            onClick={() =>
                                view({
                                    title: 'Original submission',
                                    subtitle: `Submitted by ${document.submitted_by} · ${formatDateTime(document.submitted_at)}`,
                                    facts: [
                                        ['Date Submitted', formatDate(document.submitted_at)],
                                        ['Submitted by', document.submitted_by],
                                    ],
                                    submission: {
                                        key: 'original',
                                        label: 'Original submission',
                                        attachments: originalAttachments,
                                    },
                                })
                            }
                        />
                    </ol>
                </TabsContent>
            </Tabs>

            <HistoryDialog
                open={dialogOpen}
                onOpenChange={setDialogOpen}
                record={dialog}
                onShowInPreview={(submission) => {
                    setDialogOpen(false);
                    onShowInPreview(submission);
                }}
            />
        </Card>
    );
}
