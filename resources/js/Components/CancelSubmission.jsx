import FieldError from '@/Components/FieldError';
import {
    AlertDialog,
    AlertDialogCancel,
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogFooter,
    AlertDialogHeader,
    AlertDialogTitle,
} from '@/Components/ui/alert-dialog';
import { Button } from '@/Components/ui/button';
import { Label } from '@/Components/ui/label';
import { Textarea } from '@/Components/ui/textarea';
import { useForm } from '@inertiajs/react';
import { Loader2Icon } from 'lucide-react';
import { useState } from 'react';

const REASON_MAX = 500;

/**
 * "Cancel Submission" for the submitter, while the first reviewer hasn't
 * opened the document yet. Asks for a reason, then the server sends the
 * submitter straight to the filled-in form to correct it.
 */
export default function CancelSubmission({ documentId }) {
    const [open, setOpen] = useState(false);
    const { data, setData, post, processing, errors, clearErrors } = useForm({ reason: '' });

    function confirm(event) {
        event.preventDefault();
        post(route('documents.cancel', documentId), { preserveScroll: true });
    }

    return (
        <>
            <Button variant="return" onClick={() => setOpen(true)}>
                Cancel Submission
            </Button>

            <AlertDialog
                open={open}
                onOpenChange={(next) => {
                    setOpen(next);
                    if (!next) clearErrors();
                }}
            >
                <AlertDialogContent>
                    <form onSubmit={confirm} noValidate className="grid gap-4">
                        <AlertDialogHeader>
                            <AlertDialogTitle>Cancel this submission?</AlertDialogTitle>
                            <AlertDialogDescription>
                                The reviewer hasn't opened it yet. You can correct it and submit it again.
                            </AlertDialogDescription>
                        </AlertDialogHeader>

                        <div className="grid gap-2">
                            <div className="flex items-center justify-between">
                                <Label htmlFor="cancel_reason">Reason</Label>
                                <span className="text-xs text-muted-foreground tabular-nums">
                                    {data.reason.length}/{REASON_MAX}
                                </span>
                            </div>
                            <Textarea
                                id="cancel_reason"
                                rows={3}
                                autoFocus
                                maxLength={REASON_MAX}
                                value={data.reason}
                                onChange={(e) => setData('reason', e.target.value)}
                                aria-invalid={!!errors.reason}
                                placeholder="e.g. Wrong file attached, Wrong reviewer"
                            />
                            <FieldError message={errors.reason} />
                        </div>

                        <AlertDialogFooter>
                            <AlertDialogCancel type="button">Go Back</AlertDialogCancel>
                            <Button type="submit" variant="return" disabled={processing}>
                                {processing && <Loader2Icon className="animate-spin" aria-hidden="true" />}
                                Cancel Submission
                            </Button>
                        </AlertDialogFooter>
                    </form>
                </AlertDialogContent>
            </AlertDialog>
        </>
    );
}
