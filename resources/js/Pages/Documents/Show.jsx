import AiFeedback from '@/Components/AiFeedback';
import AttachmentList from '@/Components/AttachmentList';
import CancelSubmission, { MarkChangesCompleted } from '@/Components/CancelSubmission';
import DocumentHistory from '@/Components/DocumentHistory';
import DocumentPreview from '@/Components/DocumentPreview';
import LinkCheckNotice from '@/Components/LinkCheckNotice';
import ReturnNotice from '@/Components/ReturnNotice';
import ReviewPanel, { ReviewActions, useReview } from '@/Components/ReviewPanel';
import ReviewState from '@/Components/ReviewState';
import StatusBadge from '@/Components/StatusBadge';
import Tat from '@/Components/Tat';
import { Alert, AlertDescription, AlertTitle } from '@/Components/ui/alert';
import { Button } from '@/Components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/Components/ui/card';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { formatDateTime } from '@/lib/format';
import { Head, Link } from '@inertiajs/react';
import { BanIcon, CopyIcon } from 'lucide-react';
import { useState } from 'react';

function Detail({ label, children, wide = false }) {
    return (
        <div className={wide ? 'col-span-2 min-w-0' : 'min-w-0'}>
            <dt className="text-xs text-muted-foreground">{label}</dt>
            <dd className="mt-0.5 font-medium">{children}</dd>
        </div>
    );
}

export default function Show({
    document,
    revisions,
    reviews,
    systemRecords,
    originalAttachments,
    lastReturn,
    canResubmit,
    canCancel,
    canMarkChangesCompleted,
    cancelledBySubmitter,
    review,
}) {
    const title = document.reference_number;
    const reviewController = useReview(document.id, review);

    // The preview shows the latest submission unless an older one is picked
    // from the history: { key, label, attachments }.
    const latestAttachments = revisions.length ? revisions[revisions.length - 1].attachments : originalAttachments;
    const [olderSubmission, setOlderSubmission] = useState(null);
    const shown = olderSubmission ?? { key: 'latest', attachments: latestAttachments };
    const latestAreLinks = latestAttachments.length > 0 && latestAttachments.every((a) => a.kind === 'link');

    function showInPreview(submission) {
        const isLatest = submission.key === (revisions.length ? `revision-${revisions.length}` : 'original');
        setOlderSubmission(isLatest ? null : submission);
    }

    return (
        <AuthenticatedLayout
            title={title}
            back={{ fallback: route(review ? 'reviews.index' : 'documents.index') }}
            actions={
                review ? (
                    <ReviewActions controller={reviewController} />
                ) : canResubmit ? (
                    <Button asChild>
                        <Link href={route('documents.resubmit.edit', document.id)}>Resubmit</Link>
                    </Button>
                ) : (
                    <>
                        {canMarkChangesCompleted && <MarkChangesCompleted documentId={document.id} />}
                        {canCancel && <CancelSubmission documentId={document.id} />}
                    </>
                )
            }
        >
            <Head title={title} />

            <div className="grid gap-5 lg:grid-cols-12">
                {/* Left, ~60%: the document. Stays in view below the fixed headers. */}
                <div className="h-[70svh] lg:sticky lg:top-[calc(var(--header-offset,8rem)+1.25rem)] lg:col-span-7 lg:h-[calc(100svh-var(--header-offset,8rem)-2.5rem)]">
                    <DocumentPreview
                        key={shown.key}
                        attachments={shown.attachments}
                        title={title}
                        viewing={olderSubmission?.label}
                        onShowLatest={() => setOlderSubmission(null)}
                    />
                </div>

                {/* Right, ~40%: details, the review, then the history. */}
                <div className="space-y-4 lg:col-span-5">
                    {/* Returned to Source: the latest return remarks come first. */}
                    {lastReturn && <ReturnNotice lastReturn={lastReturn} />}

                    {/* Seen by a reviewer who opens it from an older notification. */}
                    {cancelledBySubmitter && (
                        <Alert>
                            <BanIcon aria-hidden="true" />
                            <AlertTitle>This document was cancelled by the submitter</AlertTitle>
                            <AlertDescription>There is nothing to review until it is submitted again.</AlertDescription>
                        </Alert>
                    )}

                    <Card className="gap-3">
                        <CardHeader>
                            <CardTitle className="text-sm font-semibold">Document details</CardTitle>
                        </CardHeader>
                        <CardContent className="text-[13px]">
                            {document.description && (
                                <p className="mb-4 whitespace-pre-line text-foreground/90">{document.description}</p>
                            )}
                            <dl className="grid grid-cols-2 gap-x-6 gap-y-3.5">
                                <Detail label="Reference number">{document.reference_number}</Detail>
                                <Detail label="Document type">{document.document_type}</Detail>
                                <Detail label="Submitted by">{document.submitted_by}</Detail>
                                <Detail label="Date Submitted">{formatDateTime(document.submitted_at)}</Detail>
                                <Detail label={latestAreLinks ? 'Google Workspace links' : 'Files'} wide>
                                    <AttachmentList attachments={latestAttachments} />
                                </Detail>
                                <Detail label="Status">
                                    <StatusBadge status={document.status} />
                                </Detail>
                                <Detail label="Revisions">{document.revision_count}</Detail>
                                <Detail label="Review level">
                                    {document.review_level ? `Level ${document.review_level}` : '—'}
                                </Detail>
                                <Detail label="Assigned reviewer">{document.assigned_reviewer ?? '—'}</Detail>
                                <Detail label="Review state">
                                    {document.review_state ? <ReviewState state={document.review_state} /> : '—'}
                                </Detail>
                                <Detail label="TAT">
                                    <Tat
                                        days={document.tat_days}
                                        isFinal={document.tat_is_final}
                                        isOverdue={document.is_overdue}
                                    />
                                </Detail>
                            </dl>
                        </CardContent>
                    </Card>

                    {review?.duplicateWarning && (
                        <Alert className="border-status-pending/25 bg-status-pending-bg text-status-pending">
                            <CopyIcon aria-hidden="true" />
                            <AlertTitle>{review.duplicateWarning}</AlertTitle>
                            <AlertDescription className="text-status-pending/90">
                                The submitter was warned and submitted it anyway.
                            </AlertDescription>
                        </Alert>
                    )}

                    {review && <LinkCheckNotice linkChecks={review.linkChecks} />}

                    {review && <AiFeedback status={review.aiFeedbackStatus} />}

                    {review && <ReviewPanel controller={reviewController} />}

                    <DocumentHistory
                        document={document}
                        revisions={revisions}
                        reviews={reviews}
                        systemRecords={systemRecords}
                        originalAttachments={originalAttachments}
                        onShowInPreview={showInPreview}
                    />
                </div>
            </div>
        </AuthenticatedLayout>
    );
}
