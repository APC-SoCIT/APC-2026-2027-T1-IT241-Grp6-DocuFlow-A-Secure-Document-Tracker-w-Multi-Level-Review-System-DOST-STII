import FieldError from '@/Components/FieldError';
import FilterSelect from '@/Components/FilterSelect';
import { Button } from '@/Components/ui/button';
import { Card } from '@/Components/ui/card';
import { Checkbox } from '@/Components/ui/checkbox';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/Components/ui/dialog';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/Components/ui/dropdown-menu';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/Components/ui/table';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { formatDate } from '@/lib/format';
import { cn } from '@/lib/utils';
import { Head, router, useForm } from '@inertiajs/react';
import { CalendarPlusIcon, EllipsisIcon } from 'lucide-react';
import { useState } from 'react';
import { ConfirmDialog } from './Users/StatusDialogs';

const COLUMNS = ['Date', 'Name', 'Type', 'Source', ''];
const DAYS = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];
const capitalize = (day) => day[0].toUpperCase() + day.slice(1);

/**
 * "Monday to Thursday", "Monday", or "Monday, Wednesday and Friday".
 */
function describeDays(days) {
    const sorted = DAYS.filter((d) => days.includes(d));
    const names = sorted.map(capitalize);
    if (names.length === 0) return 'None';
    const consecutive = sorted.length > 2 && DAYS.indexOf(sorted.at(-1)) - DAYS.indexOf(sorted[0]) === sorted.length - 1;
    if (consecutive) return `${names[0]} to ${names.at(-1)}`;
    if (names.length === 1) return names[0];
    return `${names.slice(0, -1).join(', ')} and ${names.at(-1)}`;
}

/**
 * Add Non-Working Day, or edit one (the same form).
 */
function HolidayDialog({ holiday, types, open, onOpenChange }) {
    const { data, setData, post, put, processing, errors, clearErrors } = useForm({
        holiday_date: holiday?.date ?? '',
        name: holiday?.name ?? '',
        type: holiday?.type ?? '',
    });

    function submit(event) {
        event.preventDefault();
        const options = { preserveScroll: true, onSuccess: () => onOpenChange(false) };
        if (holiday) put(route('holiday-calendar.update', holiday.id), options);
        else post(route('holiday-calendar.store'), options);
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
                        <DialogTitle>{holiday ? 'Edit Non-Working Day' : 'Add Non-Working Day'}</DialogTitle>
                        <DialogDescription>Enter a half-day work suspension as a whole non-working day.</DialogDescription>
                    </DialogHeader>
                    <div className="grid gap-2">
                        <Label htmlFor="holiday-date">Date</Label>
                        <Input
                            id="holiday-date"
                            type="date"
                            value={data.holiday_date}
                            onChange={(e) => setData('holiday_date', e.target.value)}
                            aria-invalid={!!errors.holiday_date}
                        />
                        <FieldError message={errors.holiday_date} />
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="holiday-name">Name</Label>
                        <Input
                            id="holiday-name"
                            value={data.name}
                            maxLength={150}
                            onChange={(e) => setData('name', e.target.value)}
                            aria-invalid={!!errors.name}
                        />
                        <FieldError message={errors.name} />
                    </div>
                    <div className="grid gap-2">
                        <FilterSelect
                            id="holiday-type"
                            label="Type"
                            value={data.type}
                            onChange={(value) => setData('type', value)}
                            anyLabel="Choose the type"
                            options={Object.fromEntries(types.map((t) => [t, t]))}
                        />
                        <FieldError message={errors.type} />
                    </div>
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

/**
 * Working Days: Monday to Sunday, at least one. They count from tomorrow.
 */
function WorkingDaysDialog({ current, tomorrow, documentsInReview, open, onOpenChange }) {
    const { data, setData, post, processing, errors } = useForm({ days: current });
    const [confirming, setConfirming] = useState(false);
    const toggle = (day, checked) => setData('days', checked ? [...data.days, day] : data.days.filter((d) => d !== day));

    return (
        <>
            <Dialog open={open && !confirming} onOpenChange={onOpenChange}>
                <DialogContent>
                    <form
                        noValidate
                        className="grid gap-4"
                        onSubmit={(e) => {
                            e.preventDefault();
                            setConfirming(true);
                        }}
                    >
                        <DialogHeader>
                            <DialogTitle>Working Days</DialogTitle>
                            <DialogDescription className="sr-only">Choose the working days.</DialogDescription>
                        </DialogHeader>
                        <div className="grid gap-2.5">
                            {DAYS.map((day) => (
                                <div key={day} className="flex items-center gap-2.5">
                                    <Checkbox
                                        id={`day-${day}`}
                                        checked={data.days.includes(day)}
                                        onCheckedChange={(checked) => toggle(day, Boolean(checked))}
                                    />
                                    <Label htmlFor={`day-${day}`} className="font-normal">
                                        {capitalize(day)}
                                    </Label>
                                </div>
                            ))}
                            <FieldError message={errors.days ?? (data.days.length === 0 ? 'Choose at least one working day.' : null)} />
                        </div>
                        <DialogFooter>
                            <Button type="button" variant="outline" onClick={() => onOpenChange(false)}>
                                Cancel
                            </Button>
                            <Button type="submit" disabled={data.days.length === 0}>
                                Save
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            <ConfirmDialog
                open={confirming}
                onOpenChange={setConfirming}
                title={`Change the working days to ${describeDays(data.days)}? The new working days count from ${tomorrow}, and the TAT of ${documentsInReview} documents still in review will be updated.`}
                confirmLabel="Change Working Days"
                processing={processing}
                onConfirm={() =>
                    post(route('working-days.update'), {
                        preserveScroll: true,
                        onSuccess: () => {
                            setConfirming(false);
                            onOpenChange(false);
                        },
                        onError: () => setConfirming(false),
                    })
                }
            />
        </>
    );
}

/**
 * UC-03.5 Holiday Calendar: the working days, and the days that don't
 * count toward TAT for the selected year.
 */
export default function HolidayCalendar({ year, years, holidays, types, workingDays, workingDaysLabel, tomorrow, documentsInReview }) {
    const [dialog, setDialog] = useState(null); // { type: 'add' | 'edit' | 'remove' | 'days', holiday }
    const close = () => setDialog(null);

    return (
        <AuthenticatedLayout
            title="Holiday Calendar"
            actions={
                <Button onClick={() => setDialog({ type: 'add' })}>
                    <CalendarPlusIcon data-icon="inline-start" aria-hidden="true" />
                    Add Non-Working Day
                </Button>
            }
        >
            <Head title="Holiday Calendar" />

            <div className="space-y-4">
                <div className="flex flex-wrap items-end gap-3">
                    <div className="w-36">
                        <FilterSelect
                            id="year"
                            label="Year"
                            value={year === years[0] ? '' : String(year)}
                            onChange={(value) => router.get(route('holiday-calendar.index'), value ? { year: value } : {}, { preserveState: true })}
                            anyLabel={String(years[0])}
                            options={Object.fromEntries(years.slice(1).map((y) => [y, String(y)]))}
                        />
                    </div>
                    <div className="ml-auto flex items-center gap-3 text-[13px]">
                        <span>
                            <span className="text-muted-foreground">Working days: </span>
                            <span className="font-medium">{workingDaysLabel}</span>
                        </span>
                        <Button variant="outline" onClick={() => setDialog({ type: 'days' })}>
                            Working Days
                        </Button>
                    </div>
                </div>

                <Card className="gap-0 py-0">
                    <Table className="text-[13px]">
                        <TableHeader className="bg-muted/50">
                            <TableRow className="hover:bg-transparent">
                                {COLUMNS.map((column, i) => (
                                    <TableHead
                                        key={column || 'actions'}
                                        className={cn('h-9 text-xs font-medium text-muted-foreground', i === 0 && 'pl-4', i === COLUMNS.length - 1 && 'w-12 pr-4')}
                                    >
                                        {column}
                                    </TableHead>
                                ))}
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {holidays.length === 0 ? (
                                <TableRow className="hover:bg-transparent">
                                    <TableCell colSpan={COLUMNS.length} className="h-40 text-center">
                                        <span className="text-muted-foreground">No records found.</span>
                                    </TableCell>
                                </TableRow>
                            ) : (
                                holidays.map((holiday) => (
                                    <TableRow key={holiday.id}>
                                        <TableCell className="pl-4 whitespace-nowrap tabular-nums">{formatDate(`${holiday.date}T00:00:00`)}</TableCell>
                                        <TableCell className="font-medium">{holiday.name}</TableCell>
                                        <TableCell>{holiday.type}</TableCell>
                                        <TableCell className="text-muted-foreground">
                                            {holiday.source}
                                            {holiday.last_changed_by && (
                                                <span className="block text-xs">Last changed by {holiday.last_changed_by}</span>
                                            )}
                                        </TableCell>
                                        <TableCell className="pr-4 text-right">
                                            <DropdownMenu>
                                                <DropdownMenuTrigger asChild>
                                                    <Button variant="ghost" size="icon" aria-label={`Actions for ${holiday.name}`}>
                                                        <EllipsisIcon aria-hidden="true" />
                                                    </Button>
                                                </DropdownMenuTrigger>
                                                <DropdownMenuContent align="end">
                                                    <DropdownMenuItem onSelect={() => setDialog({ type: 'edit', holiday })}>Edit</DropdownMenuItem>
                                                    <DropdownMenuItem onSelect={() => setDialog({ type: 'remove', holiday })}>Remove</DropdownMenuItem>
                                                </DropdownMenuContent>
                                            </DropdownMenu>
                                        </TableCell>
                                    </TableRow>
                                ))
                            )}
                        </TableBody>
                    </Table>
                </Card>
            </div>

            {(dialog?.type === 'add' || dialog?.type === 'edit') && (
                <HolidayDialog key={dialog.holiday?.id ?? 'new'} holiday={dialog.holiday} types={types} open onOpenChange={close} />
            )}
            {dialog?.type === 'remove' && (
                <ConfirmDialog
                    open
                    onOpenChange={close}
                    title={`Remove ${dialog.holiday.name} (${formatDate(`${dialog.holiday.date}T00:00:00`)})? The TAT of documents still in review will be recalculated.`}
                    confirmLabel="Remove"
                    confirmVariant="destructive"
                    onConfirm={() => router.delete(route('holiday-calendar.destroy', dialog.holiday.id), { preserveScroll: true, onSuccess: close })}
                />
            )}
            {dialog?.type === 'days' && (
                <WorkingDaysDialog current={workingDays} tomorrow={tomorrow} documentsInReview={documentsInReview} open onOpenChange={close} />
            )}
        </AuthenticatedLayout>
    );
}
