import DocumentSourceField, { attachmentCount } from '@/Components/DocumentSourceField';
import FieldError from '@/Components/FieldError';
import ReturnNotice from '@/Components/ReturnNotice';
import ReviewerSelect, { ReviewerNote } from '@/Components/ReviewerSelect';
import SubmissionWarningDialog, { useConfirmableSubmit } from '@/Components/SubmissionWarningDialog';
import SubmitConfirmDialog from '@/Components/SubmitConfirmDialog';
import SubmitButton from '@/Components/SubmitButton';
import { Button } from '@/Components/ui/button';
import { Label } from '@/Components/ui/label';
import { Textarea } from '@/Components/ui/textarea';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { goBack } from '@/lib/navigation';
import { Head, useForm } from '@inertiajs/react';

const FORM_ID = 'resubmit-document-form';

/**
 * Who the resubmission goes to: back to the first reviewer, or, when they are
 * no longer available, a reviewer the submitter picks at the same level.
 */
function ResubmitToField({ form, resubmitTo }) {
    const { label, reviewer, previousReviewer, reviewers, noneAvailable } = resubmitTo;

    if (reviewer) {
        return (
            <ReviewerNote>
                This will go back to:{' '}
                <strong>
                    {reviewer.name} ({reviewer.email})
                </strong>
            </ReviewerNote>
        );
    }

    if (reviewers.length === 0) {
        return <ReviewerNote alert>{noneAvailable}</ReviewerNote>;
    }

    return (
        <div className="grid gap-3">
            <ReviewerNote>
                {previousReviewer ?? 'The first reviewer'} is no longer available. Select another {label}.
            </ReviewerNote>
            <ReviewerSelect form={form} label={label} reviewers={reviewers} />
        </div>
    );
}

/**
 * The resubmission form. With `correcting`, it is the same form filled in
 * for a cancelled resubmission, to correct and send again.
 */
export default function Resubmit({ document, lastReturn, resubmitTo, googleAccountEmail, attachmentLimits, correcting = null }) {
    const keptFiles = correcting?.files ?? [];
    const form = useForm({
        // Edited Google Docs keep their links, so the last links are filled
        // in again; uploaded files need a new upload (or, when correcting,
        // can be kept).
        source_type: document.source_type,
        links: document.links.length ? document.links : [''],
        files: [],
        keep_files: keptFiles.length > 0,
        change_note: correcting?.change_note ?? '',
        first_reviewer_id: '',
    });
    const { data, setData, processing, progress, errors } = form;
    const reviewer =
        resubmitTo.reviewer ?? resubmitTo.reviewers.find((r) => String(r.id) === data.first_reviewer_id);
    const attached = attachmentCount(data, keptFiles);
    const incomplete = !data.change_note.trim() || !reviewer || attached === 0;
    const { submit, dialog, confirmDialog } = useConfirmableSubmit(
        form,
        correcting ? route('documents.cancelled.update', document.id) : route('documents.resubmit', document.id),
        incomplete,
    );
    const name = document.reference_number;
    const title = correcting ? `Edit ${name}` : `Resubmit ${name}`;
    // A cancelled document's own page sends the submitter back here.
    const backTo = correcting ? route('documents.index') : route('documents.show', document.id);
    const noReviewer = !resubmitTo.reviewer && resubmitTo.reviewers.length === 0;

    return (
        <AuthenticatedLayout
            title={title}
            back={{ fallback: backTo }}
            surface
            actions={
                <>
                    <Button variant="outline" onClick={() => goBack(backTo)}>
                        Cancel
                    </Button>
                    <SubmitButton
                        form={FORM_ID}
                        processing={processing}
                        progress={progress}
                        busyLabel="Resubmitting…"
                        disabled={noReviewer}
                    >
                        Resubmit
                    </SubmitButton>
                </>
            }
        >
            <Head title={title} />

            <form id={FORM_ID} onSubmit={submit} noValidate className="grid gap-x-12 gap-y-10 lg:grid-cols-2">
                <section className="grid content-start gap-5">
                    {correcting && (
                        <ReviewerNote>
                            You cancelled this resubmission
                            {correcting.reason && (
                                <>
                                    : <span className="font-medium">“{correcting.reason}”</span>
                                </>
                            )}
                            . Make your corrections and resubmit it.
                        </ReviewerNote>
                    )}

                    {lastReturn && <ReturnNotice lastReturn={lastReturn} />}

                    <div className="grid gap-2">
                        <Label htmlFor="change_note" className="text-sm font-semibold">
                            Change note
                        </Label>
                        <Textarea
                            id="change_note"
                            rows={6}
                            value={data.change_note}
                            onChange={(e) => setData('change_note', e.target.value)}
                            placeholder="What did you change in response to the reviewer's remarks?"
                            aria-invalid={!!errors.change_note}
                            required
                        />
                        <FieldError message={errors.change_note} />
                    </div>

                    <div className="grid gap-2">
                        <h2 className="text-sm font-semibold">Reviewer</h2>
                        <ResubmitToField form={form} resubmitTo={resubmitTo} />
                        {resubmitTo.reviewer && <FieldError message={errors.first_reviewer_id} />}
                    </div>
                </section>

                <section>
                    <DocumentSourceField
                        form={form}
                        label="Updated attachments"
                        googleAccountEmail={googleAccountEmail}
                        limits={attachmentLimits}
                        keptFiles={keptFiles}
                    />
                </section>
            </form>

            <SubmitConfirmDialog
                {...confirmDialog}
                action="Resubmit"
                documentType={document.document_type}
                reviewerLabel={resubmitTo.label}
                reviewer={reviewer}
                sourceType={data.source_type}
                attached={attached}
                googleAccountEmail={googleAccountEmail}
            />
            <SubmissionWarningDialog {...dialog} />
        </AuthenticatedLayout>
    );
}
