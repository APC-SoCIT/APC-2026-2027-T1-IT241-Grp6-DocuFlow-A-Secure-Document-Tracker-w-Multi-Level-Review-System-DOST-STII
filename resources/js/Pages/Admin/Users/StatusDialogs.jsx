import FieldError from '@/Components/FieldError';
import FilterSelect from '@/Components/FilterSelect';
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

/**
 * A confirmation whose title is the question; an optional body holds the
 * form fields. Blocked: only the reason and a Close button.
 */
export function ConfirmDialog({ open, onOpenChange, title, blocked, children, confirmLabel, confirmVariant = 'default', processing, onConfirm }) {
    return (
        <AlertDialog open={open} onOpenChange={onOpenChange}>
            <AlertDialogContent>
                <form
                    noValidate
                    className="grid gap-4"
                    onSubmit={(e) => {
                        e.preventDefault();
                        onConfirm();
                    }}
                >
                    <AlertDialogHeader>
                        <AlertDialogTitle className="text-base leading-snug font-medium">{blocked ?? title}</AlertDialogTitle>
                        <AlertDialogDescription className="sr-only">{blocked ?? title}</AlertDialogDescription>
                    </AlertDialogHeader>
                    {!blocked && children}
                    <AlertDialogFooter>
                        <AlertDialogCancel type="button">{blocked ? 'Close' : 'Cancel'}</AlertDialogCancel>
                        {!blocked && (
                            <Button type="submit" variant={confirmVariant} disabled={processing}>
                                {confirmLabel}
                            </Button>
                        )}
                    </AlertDialogFooter>
                </form>
            </AlertDialogContent>
        </AlertDialog>
    );
}

/**
 * The replacement picker: who takes the holder's waiting documents.
 */
export function ReplacementField({ user, value, onChange, error }) {
    if (!user.waiting || user.replacements.length === 0) return null;

    return (
        <div className="grid gap-2">
            <FilterSelect
                id="replacement"
                label="Replacement"
                value={value}
                onChange={onChange}
                anyLabel="Choose a replacement"
                options={Object.fromEntries(user.replacements.map((r) => [r.id, r.name]))}
            />
            <FieldError message={error} />
        </div>
    );
}

/**
 * What happens to the holder's waiting documents, in the FD's words.
 */
export function waitingSentence(user, replacementId) {
    const replacement = user.replacements.find((r) => String(r.id) === String(replacementId));
    if (!user.waiting) return null;
    if (user.replacements.length === 0) {
        return `No other ${user.level_role} can take their ${user.waiting} waiting documents, so they will be returned to their submitters.`;
    }
    return `Their ${user.waiting} documents waiting for Level ${user.review_level} review will move to ${replacement?.name ?? 'the replacement'}.`;
}

/**
 * Disable: a reason (required) and, when the holder has documents
 * waiting, who takes them.
 */
export function DisableDialog({ user, open, onOpenChange }) {
    const { data, setData, post, processing, errors } = useForm({ reason: '', replacement_id: '' });
    const waiting = waitingSentence(user, data.replacement_id);

    return (
        <ConfirmDialog
            open={open}
            onOpenChange={onOpenChange}
            blocked={user.disable_blocked}
            title={`Disable ${user.name}'s account?${waiting ? ` ${waiting}` : ''}`}
            confirmLabel="Disable"
            confirmVariant="destructive"
            processing={processing}
            onConfirm={() => post(route('users.disable', user.id), { preserveScroll: true, onSuccess: () => onOpenChange(false) })}
        >
            <div className="grid gap-2">
                <Label htmlFor="disable-reason">Reason</Label>
                <Textarea
                    id="disable-reason"
                    value={data.reason}
                    maxLength={500}
                    placeholder="Resigned"
                    onChange={(e) => setData('reason', e.target.value)}
                    aria-invalid={!!errors.reason}
                />
                <FieldError message={errors.reason} />
            </div>
            <ReplacementField
                user={user}
                value={data.replacement_id}
                onChange={(value) => setData('replacement_id', value)}
                error={errors.replacement_id}
            />
        </ConfirmDialog>
    );
}

/**
 * Reactivate with the same role. A previous Division Chief (L3) replaces
 * the current one.
 */
export function ReactivateDialog({ user, divisionChief, open, onOpenChange }) {
    const { post, processing, errors } = useForm({});
    const replacing = user.role === 'Division Chief' && divisionChief;
    const title = replacing
        ? `Reactivate ${user.name} as Division Chief (L3)? ${divisionChief.name}'s account will be disabled, and ${divisionChief.waiting} documents waiting for Level 3 review will move to ${user.name}.`
        : `Reactivate ${user.name}'s account? They will get back their role, ${user.role_label}.`;

    return (
        <ConfirmDialog
            open={open}
            onOpenChange={onOpenChange}
            title={title}
            confirmLabel={replacing ? 'Replace' : 'Reactivate'}
            processing={processing}
            onConfirm={() => post(route('users.reactivate', user.id), { preserveScroll: true, onSuccess: () => onOpenChange(false) })}
        >
            <FieldError message={errors.status} />
        </ConfirmDialog>
    );
}
