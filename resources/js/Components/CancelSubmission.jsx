import NoteActionDialog from '@/Components/NoteActionDialog';

/**
 * "Cancel Submission" for the submitter, while the first reviewer hasn't
 * opened the document yet. Asks for a reason, then the server sends the
 * submitter straight to the filled-in form to correct it.
 */
export default function CancelSubmission({ documentId }) {
    return (
        <NoteActionDialog
            label="Cancel Submission"
            url={route('documents.cancel', documentId)}
            variant="return"
            title="Cancel this submission?"
            description="The reviewer hasn't opened it yet. You can correct it and submit it again."
            field="reason"
            fieldLabel="Reason"
            required
            placeholder="e.g. Wrong file attached, Wrong reviewer"
        />
    );
}

/**
 * "Mark Changes Completed" for the submitter of a Google Workspace link
 * document in review: the files were edited in place, so the current
 * reviewer is told, with an optional note.
 */
export function MarkChangesCompleted({ documentId }) {
    return (
        <NoteActionDialog
            label="Mark Changes Completed"
            url={route('documents.changes-completed', documentId)}
            title="Mark the changes as completed?"
            description="The current reviewer is notified. The status and review stay as they are."
            field="note"
            fieldLabel="Note"
            placeholder="e.g. Fixed the table on page 3"
        />
    );
}
