import { Alert, AlertDescription } from '@/Components/ui/alert';
import { LinkIcon } from 'lucide-react';

const files = (n) => `${n} linked ${n === 1 ? 'file' : 'files'}`;

/**
 * For the reviewer: linked files that could not be checked with Google when
 * the document was submitted.
 */
export default function LinkCheckNotice({ linkChecks: { notShared, unreachable } }) {
    if (notShared === 0 && unreachable === 0) return null;

    return (
        <Alert>
            <LinkIcon aria-hidden="true" />
            <AlertDescription className="space-y-1.5">
                {notShared > 0 && (
                    <p>
                        {files(notShared)} {notShared === 1 ? 'was' : 'were'} not shared with the DocuFlow account when this
                        was submitted, so {notShared === 1 ? 'it' : 'they'} had no duplicate check or AI feedback.
                    </p>
                )}
                {unreachable > 0 && (
                    <p>
                        DocuFlow couldn&apos;t reach Google Workspace to check {files(unreachable)} when this was submitted.
                    </p>
                )}
            </AlertDescription>
        </Alert>
    );
}
