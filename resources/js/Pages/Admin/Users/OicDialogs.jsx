import FieldError from '@/Components/FieldError';
import FilterSelect from '@/Components/FilterSelect';
import { Label } from '@/Components/ui/label';
import { Textarea } from '@/Components/ui/textarea';
import { useForm } from '@inertiajs/react';
import { ConfirmDialog } from './StatusDialogs';

/**
 * Assign OIC: who covers for the absent reviewer, and why.
 */
export function AssignOicDialog({ user, open, onOpenChange }) {
    const { data, setData, post, processing, errors } = useForm({ oic_id: '', reason: '' });
    const oic = user.oic_options.find((o) => String(o.id) === String(data.oic_id));
    const noneAvailable = user.oic_options.length === 0 ? 'No available OIC' : null;

    let title = `Assign ${oic?.name ?? 'the OIC'} as OIC for ${user.name}, ${user.role_label}? ${user.name}'s ${user.oic_waiting} waiting documents and any new ones will go to ${oic?.name ?? 'the OIC'} until the OIC period ends.`;
    if (oic?.stay) {
        title += ` ${oic.stay} of them will stay with ${user.name}, so that each level is reviewed by a different person.`;
    }

    return (
        <ConfirmDialog
            open={open}
            onOpenChange={onOpenChange}
            title={title}
            blocked={user.oic_blocked ?? noneAvailable}
            confirmLabel="Assign OIC"
            processing={processing || !data.oic_id}
            onConfirm={() => post(route('users.oic', user.id), { preserveScroll: true, onSuccess: () => onOpenChange(false) })}
        >
            <div className="grid gap-2">
                <FilterSelect
                    id="oic"
                    label="OIC"
                    value={data.oic_id}
                    onChange={(value) => setData('oic_id', value)}
                    anyLabel="Choose the OIC"
                    options={Object.fromEntries(user.oic_options.map((o) => [o.id, o.name]))}
                />
                <FieldError message={errors.oic_id} />
            </div>
            <div className="grid gap-2">
                <Label htmlFor="oic-reason">Reason</Label>
                <Textarea
                    id="oic-reason"
                    value={data.reason}
                    maxLength={500}
                    placeholder="On leave until December 4, per Office Order No. 12"
                    onChange={(e) => setData('reason', e.target.value)}
                    aria-invalid={!!errors.reason}
                />
                <FieldError message={errors.reason} />
            </div>
        </ConfirmDialog>
    );
}

/**
 * End OIC Period: the documents still with the OIC go back.
 */
export function EndOicDialog({ user, open, onOpenChange }) {
    const { post, processing, errors } = useForm({});

    return (
        <ConfirmDialog
            open={open}
            onOpenChange={onOpenChange}
            title={`End ${user.oic}'s OIC period for ${user.name}? ${user.oic_held} documents still waiting will go back to ${user.name}.`}
            confirmLabel="End OIC Period"
            processing={processing}
            onConfirm={() => post(route('users.oic.end', user.id), { preserveScroll: true, onSuccess: () => onOpenChange(false) })}
        >
            <FieldError message={errors.oic_id} />
        </ConfirmDialog>
    );
}
