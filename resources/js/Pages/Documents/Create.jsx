import DocumentSourceField, { attachmentCount } from '@/Components/DocumentSourceField';
import FieldError from '@/Components/FieldError';
import SubmissionWarningDialog, { useConfirmableSubmit } from '@/Components/SubmissionWarningDialog';
import SubmitConfirmDialog from '@/Components/SubmitConfirmDialog';
import SubmitButton from '@/Components/SubmitButton';
import { Button } from '@/Components/ui/button';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import ReviewerSelect, { ReviewerNote } from '@/Components/ReviewerSelect';
import { dropdownProps, optionClassName } from '@/Components/SelectOptions';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/Components/ui/select';
import { Textarea } from '@/Components/ui/textarea';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { formatDateTime } from '@/lib/format';
import { goBack } from '@/lib/navigation';
import { Head, useForm } from '@inertiajs/react';
import { useEffect, useState } from 'react';

const FORM_ID = 'submit-document-form';
const DESCRIPTION_MAX = 2000;

// The current time, refreshed every 30 seconds, for the read-only Date Submitted.
function useNow() {
    const [now, setNow] = useState(() => new Date());
    useEffect(() => {
        const timer = setInterval(() => setNow(new Date()), 30_000);
        return () => clearInterval(timer);
    }, []);
    return now;
}

function Optional() {
    return <span className="text-xs font-normal text-muted-foreground">Optional</span>;
}

/**
 * Who the document goes to first. A Document Source picks an Immediate
 * Supervisor (L1), an L1 picks a Section Head (L2). A Section Head's document
 * goes to the Division Chief (L3), shown read-only.
 */
function FirstReviewerField({ form, firstReview }) {
    const { level, label, reviewers, noneAvailable } = firstReview;

    if (reviewers.length === 0) {
        return (
            <div className="grid gap-2">
                <Label>{label}</Label>
                <ReviewerNote alert>{noneAvailable}</ReviewerNote>
            </div>
        );
    }

    if (level === 3) {
        const chief = reviewers[0];
        return (
            <div className="grid gap-2">
                <Label>{label}</Label>
                <ReviewerNote>
                    This document will go to the Division Chief (L3):{' '}
                    <strong>
                        {chief.name} ({chief.email})
                    </strong>
                </ReviewerNote>
                <FieldError message={form.errors.first_reviewer_id} />
            </div>
        );
    }

    return <ReviewerSelect form={form} label={label} reviewers={reviewers} />;
}

/**
 * The submission form. With `document` and `correcting`, it is the same form
 * filled in for a cancelled first submission, to correct and send again.
 */
export default function Create({
    documentTypes,
    firstReview,
    googleAccountEmail,
    attachmentLimits,
    document = null,
    correcting = null,
}) {
    const keptFiles = correcting?.files ?? [];
    const form = useForm({
        document_type: document?.document_type ?? '',
        document_type_other: document?.document_type_other ?? '',
        description: document?.description ?? '',
        source_type: document?.source_type ?? 'link', // 'link' or 'file'
        links: document?.links.length ? document.links : [''],
        files: [],
        keep_files: keptFiles.length > 0,
        first_reviewer_id: document?.first_reviewer_id ? String(document.first_reviewer_id) : '',
    });
    const { data, setData, processing, progress, errors } = form;
    const isOther = data.document_type === 'Other';
    const firstReviewer =
        firstReview.level === 3
            ? firstReview.reviewers[0]
            : firstReview.reviewers.find((r) => String(r.id) === data.first_reviewer_id);
    const attached = attachmentCount(data, keptFiles);
    const incomplete =
        !data.document_type || (isOther && !data.document_type_other.trim()) || !firstReviewer || attached === 0;
    const { submit, dialog, confirmDialog } = useConfirmableSubmit(
        form,
        document ? route('documents.cancelled.update', document.id) : route('documents.store'),
        incomplete,
    );
    const title = document ? `Edit ${document.reference_number}` : 'Submit document';
    // The reference number follows the type: a new type gets a new number.
    const typeChanged = document && data.document_type && data.document_type !== document.document_type;
    const now = useNow();
    // Nobody active at the first level: the document can't be sent anywhere.
    const noReviewer = firstReview.reviewers.length === 0;

    return (
        <AuthenticatedLayout
            title={title}
            back={{ fallback: route('documents.index') }}
            surface
            actions={
                <>
                    <Button variant="outline" onClick={() => goBack(route('documents.index'))}>
                        Cancel
                    </Button>
                    <SubmitButton
                        form={FORM_ID}
                        processing={processing}
                        progress={progress}
                        busyLabel="Submitting…"
                        disabled={noReviewer}
                    >
                        Submit
                    </SubmitButton>
                </>
            }
        >
            <Head title={title} />

            <form
                id={FORM_ID}
                onSubmit={submit}
                noValidate
                className="grid gap-x-12 gap-y-10 lg:grid-cols-2"
            >
                <section className="grid content-start gap-5">
                    {correcting && (
                        <ReviewerNote>
                            You cancelled this submission
                            {correcting.reason && (
                                <>
                                    : <span className="font-medium">“{correcting.reason}”</span>
                                </>
                            )}
                            . Make your corrections and submit it again.
                        </ReviewerNote>
                    )}

                    <h2 className="text-sm font-semibold">Document</h2>

                    <div className="grid gap-5 sm:grid-cols-2">
                        <div className={isOther ? 'grid content-start gap-2' : 'grid content-start gap-2 sm:col-span-2'}>
                            <Label htmlFor="document_type">Document type</Label>
                            <Select value={data.document_type} onValueChange={(value) => setData('document_type', value)}>
                                <SelectTrigger id="document_type" className="w-full" aria-invalid={!!errors.document_type}>
                                    <SelectValue placeholder="Select a document type" />
                                </SelectTrigger>
                                <SelectContent {...dropdownProps}>
                                    {documentTypes.map((type) => (
                                        <SelectItem key={type} value={type} className={optionClassName}>
                                            {type}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                            <FieldError message={errors.document_type} />
                            {typeChanged && (
                                <p className="text-xs text-muted-foreground">
                                    A new type gets a new reference number in place of {document.reference_number}.
                                </p>
                            )}
                        </div>

                        {isOther && (
                            <div className="grid content-start gap-2">
                                <Label htmlFor="document_type_other">Specify the document type</Label>
                                <Input
                                    id="document_type_other"
                                    value={data.document_type_other}
                                    maxLength={100}
                                    autoFocus
                                    onChange={(e) => setData('document_type_other', e.target.value)}
                                    aria-invalid={!!errors.document_type_other}
                                    placeholder="e.g. Equipment Inventory"
                                />
                                <FieldError message={errors.document_type_other} />
                            </div>
                        )}
                    </div>

                    <div className="grid gap-2">
                        <div className="flex items-center justify-between">
                            <Label htmlFor="description">
                                Description <Optional />
                            </Label>
                            <span className="text-xs text-muted-foreground tabular-nums">
                                {data.description.length}/{DESCRIPTION_MAX}
                            </span>
                        </div>
                        <Textarea
                            id="description"
                            rows={6}
                            value={data.description}
                            maxLength={DESCRIPTION_MAX}
                            onChange={(e) => setData('description', e.target.value)}
                            aria-invalid={!!errors.description}
                            placeholder="A short summary for your reviewers"
                        />
                        <FieldError message={errors.description} />
                    </div>

                    <div className="grid gap-2">
                        <Label htmlFor="date_submitted">Date Submitted</Label>
                        <Input
                            id="date_submitted"
                            readOnly
                            tabIndex={-1}
                            value={formatDateTime(now)}
                            className="bg-muted/50 text-muted-foreground"
                        />
                    </div>

                    <DocumentSourceField
                        form={form}
                        label="Attachments"
                        googleAccountEmail={googleAccountEmail}
                        limits={attachmentLimits}
                        keptFiles={keptFiles}
                    />
                </section>

                <div className="grid content-start gap-10">
                    <section className="grid content-start gap-5">
                        <h2 className="text-sm font-semibold">Reviewer</h2>
                        <FirstReviewerField form={form} firstReview={firstReview} />
                    </section>
                </div>
            </form>

            <SubmitConfirmDialog
                {...confirmDialog}
                action="Submit"
                documentType={isOther ? data.document_type_other.trim() : data.document_type}
                reviewerLabel={firstReview.label}
                reviewer={firstReviewer}
                sourceType={data.source_type}
                attached={attached}
                googleAccountEmail={googleAccountEmail}
            />
            <SubmissionWarningDialog {...dialog} />
        </AuthenticatedLayout>
    );
}
