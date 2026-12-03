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
import { useRef, useState } from 'react';

/**
 * Submit a submission form. The submitter confirms first (nothing is sent
 * before that); a form with empty required fields (`incomplete`) can't be
 * saved, so it goes straight to the server for its field errors. When the server can't read some links, finds a
 * likely duplicate or (on resubmit) sees that nothing changed, it sends the
 * form back with a warning instead of saving; the dialog then asks to go on
 * (the same form again, confirmed) or "Go Back" (keep editing). Two warnings
 * can follow each other. The form keeps its data, files included, the whole
 * time.
 */
export function useConfirmableSubmit(form, url, incomplete) {
    const [confirming, setConfirming] = useState(false);
    const [warning, setWarning] = useState(null);
    const [open, setOpen] = useState(false);
    // The warnings confirmed since "Submit" was clicked.
    const confirmed = useRef({});

    function send() {
        form.transform((values) => ({
            ...onlyChosenSource(values),
            ...confirmed.current,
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
            if (form.processing) return;
            confirmed.current = {};
            if (incomplete) {
                send();
            } else {
                setConfirming(true);
            }
        },
        confirmDialog: {
            open: confirming,
            onOpenChange: setConfirming,
            onConfirm() {
                setConfirming(false);
                send();
            },
        },
        dialog: {
            warning,
            open,
            onOpenChange: setOpen,
            onContinue() {
                confirmed.current = {
                    ...confirmed.current,
                    [warning.kind === 'links' ? 'confirm_link_check' : 'confirm_duplicate']: 1,
                };
                setOpen(false);
                send();
            },
        },
    };
}

function LinkList({ links }) {
    return (
        <ul className="list-disc space-y-1 pl-5">
            {links.map((link) => (
                <li key={link} className="break-all">
                    {link}
                </li>
            ))}
        </ul>
    );
}

const WARNINGS = {
    links: ({ not_shared: notShared, unreachable, account }) => ({
        title:
            notShared.length > 0
                ? `DocuFlow can't read ${notShared.length} of your linked files`
                : "DocuFlow couldn't reach Google Workspace to check your links",
        description: (
            <div className="space-y-3">
                {notShared.length > 0 && (
                    <>
                        <p>
                            Share each file with <strong className="break-words text-foreground">{account}</strong> as Viewer,
                            then go back and submit again. If you continue, those files get no duplicate check and no AI
                            feedback.
                        </p>
                        <LinkList links={notShared} />
                    </>
                )}
                {unreachable.length > 0 && (
                    <>
                        {notShared.length > 0 && (
                            <p className="font-medium text-foreground">
                                DocuFlow couldn&apos;t reach Google Workspace to check your links
                            </p>
                        )}
                        <p>
                            You can go back and try again later, or continue without the duplicate check and AI feedback for
                            the links.
                        </p>
                        <LinkList links={unreachable} />
                    </>
                )}
            </div>
        ),
        action: 'Continue Anyway',
    }),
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

export default function SubmissionWarningDialog({ warning, open, onOpenChange, onContinue }) {
    const text = warning ? WARNINGS[warning.kind]?.(warning) : null;

    return (
        <AlertDialog open={open} onOpenChange={onOpenChange}>
            <AlertDialogContent>
                <AlertDialogHeader>
                    <AlertDialogTitle>{text?.title}</AlertDialogTitle>
                    <AlertDialogDescription asChild>
                        <div>{text?.description}</div>
                    </AlertDialogDescription>
                </AlertDialogHeader>
                <AlertDialogFooter>
                    <AlertDialogCancel>Go Back</AlertDialogCancel>
                    <AlertDialogAction onClick={onContinue}>{text?.action ?? 'Submit Anyway'}</AlertDialogAction>
                </AlertDialogFooter>
            </AlertDialogContent>
        </AlertDialog>
    );
}
