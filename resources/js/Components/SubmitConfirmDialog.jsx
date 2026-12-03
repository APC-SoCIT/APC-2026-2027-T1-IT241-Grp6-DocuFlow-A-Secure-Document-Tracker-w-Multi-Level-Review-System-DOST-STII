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
import { Checkbox } from '@/Components/ui/checkbox';
import { Label } from '@/Components/ui/label';
import { useState } from 'react';

function SummaryRow({ label, children }) {
    return (
        <div className="grid gap-x-3 sm:grid-cols-[11rem_minmax(0,1fr)]">
            <dt className="text-muted-foreground">{label}</dt>
            <dd className="min-w-0 font-medium break-words text-foreground">{children}</dd>
        </div>
    );
}

/**
 * The last check before a submission or resubmission is sent: what is sent
 * and to whom. With Google Workspace links, the submitter also confirms that
 * the files are shared.
 *
 * action: 'Submit' or 'Resubmit'.
 */
export default function SubmitConfirmDialog({
    open,
    onOpenChange,
    onConfirm,
    action,
    documentType,
    reviewerLabel,
    reviewer,
    sourceType,
    attached,
    googleAccountEmail,
}) {
    const [shared, setShared] = useState(false);
    const [wasOpen, setWasOpen] = useState(open);
    const isLinks = sourceType === 'link';
    const kind = isLinks ? 'Google Workspace link' : 'file';

    // Ask again every time the dialog opens.
    if (open !== wasOpen) {
        setWasOpen(open);
        if (open) setShared(false);
    }

    return (
        <AlertDialog open={open} onOpenChange={onOpenChange}>
            <AlertDialogContent className="data-[size=default]:sm:max-w-lg">
                <AlertDialogHeader>
                    <AlertDialogTitle>{action} this document?</AlertDialogTitle>
                    <AlertDialogDescription asChild>
                        <dl className="grid w-full gap-2 pt-1 text-left">
                            <SummaryRow label="Document type">{documentType}</SummaryRow>
                            <SummaryRow label={reviewerLabel}>
                                {reviewer?.name}
                                <span className="block font-normal text-muted-foreground">{reviewer?.email}</span>
                            </SummaryRow>
                            <SummaryRow label="Attachments">
                                {attached} {kind}
                                {attached === 1 ? '' : 's'}
                            </SummaryRow>
                        </dl>
                    </AlertDialogDescription>
                </AlertDialogHeader>

                {isLinks && (
                    <div className="grid gap-3">
                        <div className="rounded-lg bg-muted/60 px-3.5 py-3 text-[13px] leading-relaxed">
                            <p>Before you submit, make sure you have:</p>
                            <ul className="list-disc pl-5">
                                <li>
                                    given <strong>{reviewer?.name}</strong> Commenter access to each file, and
                                </li>
                                <li>
                                    shared each file with <strong className="break-words">{googleAccountEmail}</strong> as
                                    Viewer.
                                </li>
                            </ul>
                        </div>
                        <Label className="font-normal">
                            <Checkbox
                                checked={shared}
                                onCheckedChange={(checked) => setShared(checked === true)}
                                required
                            />
                            I&apos;ve shared the files.
                        </Label>
                    </div>
                )}

                <AlertDialogFooter>
                    <AlertDialogCancel>Cancel</AlertDialogCancel>
                    <AlertDialogAction disabled={isLinks && !shared} onClick={onConfirm}>
                        {action}
                    </AlertDialogAction>
                </AlertDialogFooter>
            </AlertDialogContent>
        </AlertDialog>
    );
}
