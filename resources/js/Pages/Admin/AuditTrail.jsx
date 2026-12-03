import FilterSelect from '@/Components/FilterSelect';
import { Alert, AlertDescription } from '@/Components/ui/alert';
import { Button } from '@/Components/ui/button';
import { Card } from '@/Components/ui/card';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/Components/ui/dropdown-menu';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '@/Components/ui/sheet';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/Components/ui/table';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { formatDateTime } from '@/lib/format';
import { Head, router } from '@inertiajs/react';
import { ChevronDownIcon, DownloadIcon, OctagonXIcon } from 'lucide-react';
import { useState } from 'react';

const COLUMNS = ['Date and time', 'Account name', 'Role', 'Action', 'Affected Account or Document'];

function apply(filters) {
    const cleaned = Object.fromEntries(Object.entries(filters).filter(([, value]) => value));
    router.get(route('audit-trail.index'), cleaned, { preserveState: true, preserveScroll: true, replace: true });
}

/**
 * Filters, applied as they change: date range, account, role, action type,
 * reference number.
 */
function Filters({ filters, accounts, roles, actions }) {
    const set = (field, value) => apply({ ...filters, [field]: value });
    const [reference, setReference] = useState(filters.reference ?? '');
    const filtering = Object.keys(filters).length > 0;

    return (
        <div className="flex flex-wrap items-end gap-3">
            <div className="grid w-40 gap-1.5">
                <Label htmlFor="filter-from" className="text-xs text-muted-foreground">
                    From
                </Label>
                <Input id="filter-from" type="date" value={filters.from ?? ''} onChange={(e) => set('from', e.target.value)} />
            </div>
            <div className="grid w-40 gap-1.5">
                <Label htmlFor="filter-to" className="text-xs text-muted-foreground">
                    To
                </Label>
                <Input id="filter-to" type="date" value={filters.to ?? ''} onChange={(e) => set('to', e.target.value)} />
            </div>
            <div className="w-52">
                <FilterSelect
                    id="filter-account"
                    label="Account"
                    value={filters.account}
                    onChange={(value) => set('account', value)}
                    anyLabel="All accounts"
                    options={Object.fromEntries(accounts.map((a) => [a.id, a.name]))}
                />
            </div>
            <div className="w-52">
                <FilterSelect
                    id="filter-role"
                    label="Role"
                    value={filters.role}
                    onChange={(value) => set('role', value)}
                    anyLabel="All roles"
                    options={Object.fromEntries(roles.map((r) => [r.id, r.label]))}
                />
            </div>
            <div className="w-56">
                <FilterSelect
                    id="filter-action"
                    label="Action"
                    value={filters.action}
                    onChange={(value) => set('action', value)}
                    anyLabel="All actions"
                    options={actions}
                />
            </div>
            <form
                className="grid w-48 gap-1.5"
                onSubmit={(e) => {
                    e.preventDefault();
                    set('reference', reference.trim());
                }}
            >
                <Label htmlFor="filter-reference" className="text-xs text-muted-foreground">
                    Reference number
                </Label>
                <Input
                    id="filter-reference"
                    value={reference}
                    onChange={(e) => setReference(e.target.value)}
                    onBlur={() => reference.trim() !== (filters.reference ?? '') && set('reference', reference.trim())}
                    placeholder="MEMO-2026-00001"
                />
            </form>
            {filtering && (
                <Button
                    variant="outline"
                    onClick={() => {
                        setReference('');
                        apply({});
                    }}
                >
                    Clear
                </Button>
            )}
        </div>
    );
}

// Old and new values side by side, when the record has them.
function Changes({ oldValues, newValues }) {
    if (!oldValues && !newValues) return null;
    const keys = [...new Set([...Object.keys(oldValues ?? {}), ...Object.keys(newValues ?? {})])];
    const show = (value) =>
        value === undefined || value === null ? '—' : typeof value === 'object' ? JSON.stringify(value) : String(value);

    return (
        <div className="overflow-hidden rounded-lg border">
            <Table className="text-[13px]">
                <TableHeader className="bg-muted/50">
                    <TableRow className="hover:bg-transparent">
                        <TableHead className="h-8 pl-3 text-xs">Field</TableHead>
                        <TableHead className="h-8 text-xs">Old value</TableHead>
                        <TableHead className="h-8 pr-3 text-xs">New value</TableHead>
                    </TableRow>
                </TableHeader>
                <TableBody>
                    {keys.map((key) => (
                        <TableRow key={key} className="hover:bg-transparent">
                            <TableCell className="pl-3 align-top text-muted-foreground">{key}</TableCell>
                            <TableCell className="align-top break-all whitespace-normal">{show(oldValues?.[key])}</TableCell>
                            <TableCell className="pr-3 align-top break-all whitespace-normal">{show(newValues?.[key])}</TableCell>
                        </TableRow>
                    ))}
                </TableBody>
            </Table>
        </div>
    );
}

function Details({ record, open, onOpenChange }) {
    return (
        <Sheet open={open} onOpenChange={onOpenChange}>
            <SheetContent className="w-full gap-0 sm:max-w-lg">
                {record && (
                    <>
                        <SheetHeader>
                            <SheetTitle>{record.action}</SheetTitle>
                            <SheetDescription>{formatDateTime(record.at)}</SheetDescription>
                        </SheetHeader>
                        <div className="space-y-5 overflow-y-auto px-4 pb-6">
                            <dl className="grid grid-cols-[8rem_1fr] gap-x-3 gap-y-2 text-[13px]">
                                <dt className="text-muted-foreground">Date and time</dt>
                                <dd>{formatDateTime(record.at)}</dd>
                                <dt className="text-muted-foreground">Account name</dt>
                                <dd>{record.account}</dd>
                                <dt className="text-muted-foreground">Role</dt>
                                <dd>{record.role}</dd>
                                <dt className="text-muted-foreground">Action</dt>
                                <dd>{record.action}</dd>
                                <dt className="text-muted-foreground">Affected Account or Document</dt>
                                <dd>{record.target}</dd>
                                {record.details && (
                                    <>
                                        <dt className="text-muted-foreground">Details</dt>
                                        <dd className="whitespace-pre-line">{record.details}</dd>
                                    </>
                                )}
                            </dl>
                            <Changes oldValues={record.old_values} newValues={record.new_values} />
                        </div>
                    </>
                )}
            </SheetContent>
        </Sheet>
    );
}

function Pagination({ records }) {
    if (records.last_page <= 1) return null;
    const visit = (url) => url && router.visit(url, { preserveState: true, preserveScroll: false });

    return (
        <div className="flex items-center justify-between gap-3 border-t px-4 py-2.5 text-[13px] text-muted-foreground">
            <span>
                Page {records.current_page} of {records.last_page}
            </span>
            <div className="flex gap-2">
                <Button variant="outline" size="sm" disabled={!records.prev_page_url} onClick={() => visit(records.prev_page_url)}>
                    Previous
                </Button>
                <Button variant="outline" size="sm" disabled={!records.next_page_url} onClick={() => visit(records.next_page_url)}>
                    Next
                </Button>
            </div>
        </div>
    );
}

/**
 * UC-03.1 View Audit Trail: every recorded action, newest first, with
 * filters, a read-only details panel, and Export (CSV or PDF) of the
 * filtered records.
 */
export default function AuditTrail({ records, loadError, filters, accounts, roles, actions }) {
    const [selected, setSelected] = useState(null);
    const [open, setOpen] = useState(false);
    const exportUrl = (format) => route('audit-trail.export', { ...filters, format });

    return (
        <AuthenticatedLayout
            title="Audit Trail"
            actions={
                <DropdownMenu>
                    <DropdownMenuTrigger asChild>
                        <Button variant="outline">
                            <DownloadIcon data-icon="inline-start" aria-hidden="true" />
                            Export
                            <ChevronDownIcon data-icon="inline-end" aria-hidden="true" />
                        </Button>
                    </DropdownMenuTrigger>
                    <DropdownMenuContent align="end">
                        <DropdownMenuItem asChild>
                            <a href={exportUrl('csv')}>CSV</a>
                        </DropdownMenuItem>
                        <DropdownMenuItem asChild>
                            <a href={exportUrl('pdf')}>PDF</a>
                        </DropdownMenuItem>
                    </DropdownMenuContent>
                </DropdownMenu>
            }
        >
            <Head title="Audit Trail" />

            <div className="space-y-4">
                <Filters filters={filters} accounts={accounts} roles={roles} actions={actions} />

                {loadError ? (
                    <Alert variant="destructive">
                        <OctagonXIcon aria-hidden="true" />
                        <AlertDescription className="flex flex-wrap items-center gap-3 text-destructive">
                            The audit trail could not be loaded.
                            <Button variant="outline" size="sm" onClick={() => router.reload()}>
                                Try again
                            </Button>
                        </AlertDescription>
                    </Alert>
                ) : (
                    <Card className="gap-0 py-0">
                        <Table className="text-[13px]">
                            <TableHeader className="bg-muted/50">
                                <TableRow className="hover:bg-transparent">
                                    {COLUMNS.map((column, i) => (
                                        <TableHead
                                            key={column}
                                            className={
                                                'h-9 text-xs font-medium text-muted-foreground' +
                                                (i === 0 ? ' pl-4' : '') +
                                                (i === COLUMNS.length - 1 ? ' pr-4' : '')
                                            }
                                        >
                                            {column}
                                        </TableHead>
                                    ))}
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {records.data.length === 0 ? (
                                    <TableRow className="hover:bg-transparent">
                                        <TableCell colSpan={COLUMNS.length} className="h-40 text-center">
                                            <span className="text-muted-foreground">No records found.</span>
                                        </TableCell>
                                    </TableRow>
                                ) : (
                                    records.data.map((record) => (
                                        <TableRow
                                            key={record.id}
                                            tabIndex={0}
                                            className="cursor-pointer"
                                            onClick={() => {
                                                setSelected(record);
                                                setOpen(true);
                                            }}
                                            onKeyDown={(e) => {
                                                if (e.key === 'Enter') {
                                                    setSelected(record);
                                                    setOpen(true);
                                                }
                                            }}
                                        >
                                            <TableCell className="pl-4 whitespace-nowrap tabular-nums">{formatDateTime(record.at)}</TableCell>
                                            <TableCell>{record.account}</TableCell>
                                            <TableCell className="text-muted-foreground">{record.role}</TableCell>
                                            <TableCell>{record.action}</TableCell>
                                            <TableCell className="pr-4">{record.target}</TableCell>
                                        </TableRow>
                                    ))
                                )}
                            </TableBody>
                        </Table>
                        <Pagination records={records} />
                    </Card>
                )}
            </div>

            <Details record={selected} open={open} onOpenChange={setOpen} />
        </AuthenticatedLayout>
    );
}
