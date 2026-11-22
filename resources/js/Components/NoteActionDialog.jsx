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

const NOTE_MAX = 500;

function Optional() {
    return <span className="text-xs font-normal text-muted-foreground">Optional</span>;
}

/**
 * A header button that opens a confirmation with one short text field
 * (a reason or a note), then posts it. The confirm button repeats the
 * action's name.
 *
 * field: the form field ('reason', 'note'); required: whether it may be empty.
 */
export default function NoteActionDialog({
    label,
    url,
    variant = 'outline',
    title,
    description,
    field,
    fieldLabel,
    required = false,
    placeholder,
}) {
    const [open, setOpen] = useState(false);
    const { data, setData, post, processing, errors, clearErrors, reset } = useForm({ [field]: '' });
    const id = `action-${field}`;

    function confirm(event) {
        event.preventDefault();
        post(url, {
            preserveScroll: true,
            onSuccess: () => {
                setOpen(false);
                reset();
            },
        });
    }

    return (
        <>
            <Button variant={variant} onClick={() => setOpen(true)}>
                {label}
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
                            <AlertDialogTitle>{title}</AlertDialogTitle>
                            <AlertDialogDescription>{description}</AlertDialogDescription>
                        </AlertDialogHeader>

                        <div className="grid gap-2">
                            <div className="flex items-center justify-between">
                                <Label htmlFor={id}>
                                    {fieldLabel} {!required && <Optional />}
                                </Label>
                                <span className="text-xs text-muted-foreground tabular-nums">
                                    {data[field].length}/{NOTE_MAX}
                                </span>
                            </div>
                            <Textarea
                                id={id}
                                rows={3}
                                autoFocus
                                maxLength={NOTE_MAX}
                                value={data[field]}
                                onChange={(e) => setData(field, e.target.value)}
                                aria-invalid={!!errors[field]}
                                placeholder={placeholder}
                            />
                            <FieldError message={errors[field]} />
                        </div>

                        <AlertDialogFooter>
                            <AlertDialogCancel type="button">Go Back</AlertDialogCancel>
                            <Button type="submit" variant={variant === 'outline' ? 'default' : variant} disabled={processing}>
                                {processing && <Loader2Icon className="animate-spin" aria-hidden="true" />}
                                {label}
                            </Button>
                        </AlertDialogFooter>
                    </form>
                </AlertDialogContent>
            </AlertDialog>
        </>
    );
}
