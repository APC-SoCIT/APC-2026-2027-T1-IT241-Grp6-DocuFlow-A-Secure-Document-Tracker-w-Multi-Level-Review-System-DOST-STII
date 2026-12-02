import FieldError from '@/Components/FieldError';
import FilterSelect from '@/Components/FilterSelect';
import { useForm } from '@inertiajs/react';
import { ConfirmDialog, ReplacementField, waitingSentence } from './StatusDialogs';

/**
 * Change Role: the four roles except the current one, and, when the holder
 * has documents waiting, who takes them. Making someone the Division Chief
 * (L3) replaces the current one.
 */
export default function RoleDialog({ user, roles, divisionChief, open, onOpenChange }) {
    const { data, setData, post, processing, errors } = useForm({ role: '', replacement_id: '' });
    const options = Object.fromEntries(Object.entries(roles).filter(([name]) => name !== user.role));
    const toChief = data.role === 'Division Chief';
    const waiting = waitingSentence(user, data.replacement_id);
    const roleLabel = roles[data.role] ?? 'the new role';

    let title;
    if (toChief && divisionChief) {
        title = `Make ${user.name} the Division Chief (L3)? ${divisionChief.name}'s account will be disabled, and ${divisionChief.waiting} documents waiting for Level 3 review will move to ${user.name}.`;
        if (waiting) title += ` ${waiting}`;
    } else {
        title = `Change ${user.name} to ${roleLabel}?${waiting ? ` ${waiting}` : ''}`;
    }

    const blocked = user.role_blocked ?? (toChief ? user.division_chief_blocked : null);

    return (
        <ConfirmDialog
            open={open}
            onOpenChange={onOpenChange}
            title={title}
            blocked={user.role_blocked}
            confirmLabel={toChief && divisionChief ? 'Replace' : 'Change Role'}
            processing={processing || Boolean(blocked) || !data.role}
            onConfirm={() => post(route('users.role', user.id), { preserveScroll: true, onSuccess: () => onOpenChange(false) })}
        >
            <div className="grid gap-2">
                <FilterSelect
                    id="new-role"
                    label="New role"
                    value={data.role}
                    onChange={(value) => setData('role', value)}
                    anyLabel="Choose a role"
                    options={options}
                />
                <FieldError message={errors.role ?? (toChief ? user.division_chief_blocked : null)} />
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
