import FieldError from '@/Components/FieldError';
import FilterSelect from '@/Components/FilterSelect';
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
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/Components/ui/dialog';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { useForm } from '@inertiajs/react';
import { useState } from 'react';

function Field({ id, label, error, children }) {
    return (
        <div className="grid gap-2">
            <Label htmlFor={id}>{label}</Label>
            {children}
            <FieldError message={error} />
        </div>
    );
}

/**
 * Add Account: email address, temporary full name, role. Adding a Division
 * Chief (L3) while one is active asks to confirm the replacement first.
 */
export function AddAccountDialog({ open, onOpenChange, roles, divisionChief }) {
    const { data, setData, post, transform, processing, errors, reset, clearErrors } = useForm({
        email: '',
        full_name: '',
        role: '',
    });
    const [confirming, setConfirming] = useState(false);

    const send = (confirmReplace) => {
        transform((form) => ({ ...form, confirm_replace: confirmReplace }));
        post(route('users.store'), {
            preserveScroll: true,
            onSuccess: () => {
                setConfirming(false);
                onOpenChange(false);
                reset();
            },
            onError: () => setConfirming(false),
        });
    };

    function submit(event) {
        event.preventDefault();
        if (data.role === 'Division Chief' && divisionChief) {
            setConfirming(true);
            return;
        }
        send(false);
    }

    const name = data.full_name.trim() || 'this account';

    return (
        <>
            <Dialog
                open={open}
                onOpenChange={(next) => {
                    onOpenChange(next);
                    if (!next) clearErrors();
                }}
            >
                <DialogContent>
                    <form onSubmit={submit} noValidate className="grid gap-4">
                        <DialogHeader>
                            <DialogTitle>Add Account</DialogTitle>
                        </DialogHeader>
                        <Field id="add-email" label="Email address" error={errors.email}>
                            <Input
                                id="add-email"
                                type="email"
                                value={data.email}
                                onChange={(e) => setData('email', e.target.value)}
                                aria-invalid={!!errors.email}
                            />
                        </Field>
                        <Field id="add-name" label="Temporary full name" error={errors.full_name}>
                            <Input
                                id="add-name"
                                value={data.full_name}
                                maxLength={150}
                                onChange={(e) => setData('full_name', e.target.value)}
                                aria-invalid={!!errors.full_name}
                            />
                        </Field>
                        <div className="grid gap-2">
                            <FilterSelect
                                id="add-role"
                                label="Role"
                                value={data.role}
                                onChange={(value) => setData('role', value)}
                                anyLabel="Choose a role"
                                options={roles}
                            />
                            <FieldError message={errors.role} />
                        </div>
                        <DialogFooter>
                            <Button type="button" variant="outline" onClick={() => onOpenChange(false)}>
                                Cancel
                            </Button>
                            <Button type="submit" disabled={processing}>
                                Add Account
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            <AlertDialog open={confirming} onOpenChange={setConfirming}>
                <AlertDialogContent>
                    <AlertDialogHeader>
                        <AlertDialogTitle className="text-base leading-snug font-medium">
                            Add {name} as the new Division Chief (L3)? {divisionChief?.name}'s account will be disabled, and{' '}
                            {divisionChief?.waiting} documents waiting for Level 3 review will move to {name}.
                        </AlertDialogTitle>
                        <AlertDialogDescription className="sr-only">Confirm the replacement.</AlertDialogDescription>
                    </AlertDialogHeader>
                    <AlertDialogFooter>
                        <AlertDialogCancel>Cancel</AlertDialogCancel>
                        <AlertDialogAction disabled={processing} onClick={() => send(true)}>
                            Replace
                        </AlertDialogAction>
                    </AlertDialogFooter>
                </AlertDialogContent>
            </AlertDialog>
        </>
    );
}

/**
 * Edit an account: the email address, and the full name until the first login.
 */
export function EditAccountDialog({ user, open, onOpenChange }) {
    const { data, setData, put, processing, errors, clearErrors } = useForm({
        email: user.email,
        full_name: user.name,
    });
    const nameLocked = Boolean(user.last_login_at);

    function submit(event) {
        event.preventDefault();
        put(route('users.update', user.id), { preserveScroll: true, onSuccess: () => onOpenChange(false) });
    }

    return (
        <Dialog
            open={open}
            onOpenChange={(next) => {
                onOpenChange(next);
                if (!next) clearErrors();
            }}
        >
            <DialogContent>
                <form onSubmit={submit} noValidate className="grid gap-4">
                    <DialogHeader>
                        <DialogTitle>Edit Account</DialogTitle>
                        <DialogDescription>{user.name}</DialogDescription>
                    </DialogHeader>
                    <Field id="edit-email" label="Email address" error={errors.email}>
                        <Input
                            id="edit-email"
                            type="email"
                            value={data.email}
                            onChange={(e) => setData('email', e.target.value)}
                            aria-invalid={!!errors.email}
                        />
                    </Field>
                    <Field id="edit-name" label="Full name" error={errors.full_name}>
                        <Input
                            id="edit-name"
                            value={data.full_name}
                            maxLength={150}
                            readOnly={nameLocked}
                            onChange={(e) => setData('full_name', e.target.value)}
                            aria-invalid={!!errors.full_name}
                        />
                        {nameLocked && (
                            <p className="text-xs text-muted-foreground">
                                The full name can only be changed before the first login.
                            </p>
                        )}
                    </Field>
                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={() => onOpenChange(false)}>
                            Cancel
                        </Button>
                        <Button type="submit" disabled={processing}>
                            Save
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
