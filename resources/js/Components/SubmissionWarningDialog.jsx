import { onlyChosenSource } from '@/Components/DocumentSourceField';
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
import { useState } from 'react';

/**
 * Submit a submission form. When the server finds a likely duplicate (or, on
 * resubmit, nothing changed), it sends the form back with a warning instead
 * of saving; the dialog then asks to "Submit Anyway" (the same form again,
 * confirmed) or "Go Back" (keep editing). The form keeps its data, files
 * included, the whole time.
 */
export function useConfirmableSubmit(form, url) {
    const [warning, setWarning] = useState(null);
    const [open, setOpen] = useState(false);

    function send(confirmed) {
        form.transform((values) => ({
            ...onlyChosenSource(values),
            ...(confirmed ? { confirm_duplicate: 1 } : {}),
        }));
        form.post(url, {
            forceFormData: true,
            preserveState: true,
            preserveScroll: (page) => Boolean(page.props.flash?.submissionWarning),
            onSuccess: (page) => {
                const next = page.props.flash?.submissionWarning;
                if (next) {
                    setWarning(next);
                    setOpen(true);
                }
            },
        });
    }

    return {
        submit(event) {
            event.preventDefault();
            send(false);
        },
        dialog: {
            warning,
            open,
            onOpenChange: setOpen,
            onSubmitAnyway() {
                setOpen(false);
                send(true);
            },
        },
    };
}

const WARNINGS = {
    duplicate: (warning) => ({
        title: 'Possible duplicate',
        description: (
            <>
                This looks like a duplicate of <strong className="text-foreground">{warning.reference_number}</strong>.
            </>
        ),
    }),
    unchanged: () => ({
        title: 'Nothing changed',
        description: 'Nothing was changed since the last revision.',
    }),
};

export default function SubmissionWarningDialog({ warning, open, onOpenChange, onSubmitAnyway }) {
    const text = warning ? WARNINGS[warning.kind]?.(warning) : null;

    return (
        <AlertDialog open={open} onOpenChange={onOpenChange}>
            <AlertDialogContent>
                <AlertDialogHeader>
                    <AlertDialogTitle>{text?.title}</AlertDialogTitle>
                    <AlertDialogDescription>{text?.description}</AlertDialogDescription>
                </AlertDialogHeader>
                <AlertDialogFooter>
                    <AlertDialogCancel>Go Back</AlertDialogCancel>
                    <AlertDialogAction onClick={onSubmitAnyway}>Submit Anyway</AlertDialogAction>
                </AlertDialogFooter>
            </AlertDialogContent>
        </AlertDialog>
    );
}
