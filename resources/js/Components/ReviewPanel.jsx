import FieldError from '@/Components/FieldError';
import {
    AlertDialog,
    AlertDialogAction,
    AlertDialogCancel,
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogFooter,
    AlertDialogHeader,
    AlertDialogTitle,
} from '@/Components/ui/alert-dialog';
import { Button } from '@/Components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/Components/ui/card';
import { Checkbox } from '@/Components/ui/checkbox';
import { Label } from '@/Components/ui/label';
import { ReviewerOption, dropdownProps, optionClassName } from '@/Components/SelectOptions';
import { Select, SelectContent, SelectGroup, SelectItem, SelectLabel, SelectTrigger, SelectValue } from '@/Components/ui/select';
import { Textarea } from '@/Components/ui/textarea';
import { useForm } from '@inertiajs/react';
import { Loader2Icon } from 'lucide-react';
import { useState } from 'react';

const FINAL = 'Your review will be recorded and cannot be changed afterwards.';

// "Name (email)" in bold, for the confirmation texts.
function Person({ person }) {
    return (
        <strong className="text-foreground">
            {person.name} ({person.email})
        </strong>
    );
}

// Same wording as the server-side validation messages.
const MESSAGES = {
    remarks: 'Add your official remarks. When you return a document, they tell the Document Source what to change.',
    l2_reviewer_id: 'Select a Section Head (L2) to forward to.',
};

// Button label, label while saving, button variant and confirm text per
// action. The confirm button is named after the action.
function actionConfig(action, { l2, l3, submitterName }) {
    return {
        return: {
            label: 'Return',
            busy: 'Returning…',
            variant: 'return',
            title: 'Return this document?',
            description: (
                <>
                    This document will be returned to <strong className="text-foreground">{submitterName}</strong>. After it
                    is resubmitted, it restarts at its first review level with the same first reviewer. {FINAL}
                </>
            ),
        },
        forward: {
            label: 'Forward',
            busy: 'Forwarding…',
            variant: 'default',
            title: 'Forward to the Section Head (L2)?',
            description: (
                <>
                    {FINAL} This document will go to {l2 ? <Person person={l2} /> : 'the selected Section Head (L2)'}.
                </>
            ),
        },
        endorse: {
            label: 'Endorse',
            busy: 'Endorsing…',
            variant: 'default',
            title: 'Endorse to the Division Chief (L3)?',
            description: (
                <>
                    {FINAL} This document will go to {l3 ? <Person person={l3} /> : 'the Division Chief (L3)'}.
                </>
            ),
        },
        approve: {
            label: 'Approve',
            busy: 'Approving…',
            variant: 'approve',
            title: 'Approve this document?',
            description: `${FINAL} The document will be marked Approved - Complete.`,
        },
    }[action];
}

const NEXT_ACTION = { 1: 'forward', 2: 'endorse', 3: 'approve' };

/**
 * The review form's state, shared by the review card (official remarks, L2
 * choice) and the action buttons in the page header.
 * L1 = Return or Forward (to a chosen L2). L2 = Return or Endorse (to the
 * active Division Chief). L3 = Return or Approve. Every action asks for
 * confirmation first, since reviews are final. `review` is null when this
 * person can't review the document.
 */
export function useReview(documentId, review) {
    const form = useForm({
        action: '',
        remarks: '',
        l2_reviewer_id: '',
        mark_for_ai: false,
    });
    const { data, post, transform, setError, clearErrors } = form;
    // The action being confirmed stays set while the dialog animates closed.
    const [confirming, setConfirming] = useState(null);
    const [dialogOpen, setDialogOpen] = useState(false);
    const [submitted, setSubmitted] = useState(null);

    const names = {
        l2: review?.l2Reviewers?.find((r) => String(r.id) === data.l2_reviewer_id),
        l3: review?.l3Reviewer,
        submitterName: review?.submitterName,
    };

    // Catch empty fields before asking for confirmation.
    function missingFor(action) {
        const missing = {};
        if (!data.remarks.trim()) missing.remarks = MESSAGES.remarks;
        if (action === 'forward' && !data.l2_reviewer_id) missing.l2_reviewer_id = MESSAGES.l2_reviewer_id;
        return missing;
    }

    function start(action) {
        clearErrors();
        const missing = missingFor(action);
        if (Object.keys(missing).length) {
            setError(missing);
            // The buttons are in the header; bring the fields that need work into view.
            window.document.getElementById('review-card')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
            return;
        }
        setConfirming(action);
        setDialogOpen(true);
    }

    function act(action) {
        setSubmitted(action);
        transform((values) => ({ ...values, action }));
        post(route('reviews.store', documentId), {
            // Stay put for field errors; scroll up when a blocked-action banner shows.
            preserveScroll: (page) => Object.keys(page.props.errors ?? {}).length > 0,
        });
    }

    return {
        review,
        form,
        names,
        confirming,
        dialogOpen,
        setDialogOpen,
        submitted,
        start,
        act,
    };
}

/**
 * Return plus Forward / Endorse / Approve, and the confirmation dialog.
 * Shown in the page header.
 */
export function ReviewActions({ controller }) {
    const { review, form, names, confirming, dialogOpen, setDialogOpen, submitted, start, act } = controller;
    const confirm = confirming ? actionConfig(confirming, names) : null;

    function actionButton(action) {
        const config = actionConfig(action, names);
        const busy = form.processing && submitted === action;
        // Forward or Endorse with nobody to send it to; Return always works.
        const unavailable = action !== 'return' && Boolean(review.unavailable);

        return (
            <Button
                variant={config.variant}
                disabled={form.processing || unavailable}
                title={unavailable ? review.unavailable : undefined}
                onClick={() => start(action)}
            >
                {busy && <Loader2Icon className="animate-spin" aria-hidden="true" />}
                {busy ? config.busy : config.label}
            </Button>
        );
    }

    return (
        <>
            {actionButton('return')}
            {actionButton(NEXT_ACTION[review.level])}

            <AlertDialog open={dialogOpen} onOpenChange={setDialogOpen}>
                <AlertDialogContent>
                    <AlertDialogHeader>
                        <AlertDialogTitle>{confirm?.title}</AlertDialogTitle>
                        <AlertDialogDescription>{confirm?.description}</AlertDialogDescription>
                    </AlertDialogHeader>
                    <AlertDialogFooter>
                        <AlertDialogCancel>Cancel</AlertDialogCancel>
                        <AlertDialogAction variant={confirm?.variant} onClick={() => act(confirming)}>
                            {confirm?.label}
                        </AlertDialogAction>
                    </AlertDialogFooter>
                </AlertDialogContent>
            </AlertDialog>
        </>
    );
}

/**
 * Right-column review card: the official remarks, and at Level 1 the
 * Section Head (L2) to forward to.
 */
export default function ReviewPanel({ controller }) {
    const { review, form } = controller;
    const { data, setData, errors } = form;

    return (
        <Card id="review-card" className="scroll-mt-[calc(var(--header-offset,8rem)+1rem)] gap-0">
            <CardHeader className="pb-3">
                <CardTitle className="text-sm font-semibold">Your review</CardTitle>
            </CardHeader>

            <CardContent className="space-y-4">
                <div className="grid gap-2">
                    <Label htmlFor="remarks" className="text-[13px]">
                        Official remarks
                    </Label>
                    <Textarea
                        id="remarks"
                        rows={5}
                        value={data.remarks}
                        onChange={(e) => setData('remarks', e.target.value)}
                        aria-invalid={!!errors.remarks}
                        placeholder="If you return the document, the Document Source sees these."
                    />
                    <FieldError message={errors.remarks} />
                </div>

                {/* Not for "Other" documents. */}
                {review.canMarkForAi && (
                    <div className="flex items-center gap-2.5">
                        <Checkbox
                            id="mark-for-ai"
                            checked={data.mark_for_ai}
                            onCheckedChange={(checked) => setData('mark_for_ai', Boolean(checked))}
                        />
                        <Label htmlFor="mark-for-ai" className="text-[13px] font-normal">
                            Mark my remarks for AI knowledge review
                        </Label>
                    </div>
                )}

                {review.unavailable && (
                    <p role="alert" className="rounded-lg bg-status-returned-bg px-3.5 py-3 text-[13px] text-status-returned">
                        {review.unavailable}. You can still return the document.
                    </p>
                )}

                {review.level === 1 && review.l2Reviewers.length > 0 && (
                    <div className="grid gap-2">
                        <Label htmlFor="l2_reviewer_id" className="text-[13px]">
                            Forward to Section Head (L2)
                        </Label>
                        <Select value={data.l2_reviewer_id} onValueChange={(value) => setData('l2_reviewer_id', value)}>
                            <SelectTrigger id="l2_reviewer_id" className="w-full" aria-invalid={!!errors.l2_reviewer_id}>
                                <SelectValue placeholder="Select a reviewer" />
                            </SelectTrigger>
                            <SelectContent {...dropdownProps}>
                                <SelectGroup>
                                    <SelectLabel>Section Heads (L2)</SelectLabel>
                                    {review.l2Reviewers.map((reviewer) => (
                                        <SelectItem key={reviewer.id} value={String(reviewer.id)} className={optionClassName}>
                                            <ReviewerOption name={reviewer.name} email={reviewer.email} />
                                        </SelectItem>
                                    ))}
                                </SelectGroup>
                            </SelectContent>
                        </Select>
                        <FieldError message={errors.l2_reviewer_id} />
                    </div>
                )}

                <FieldError message={errors.action} />
            </CardContent>
        </Card>
    );
}
