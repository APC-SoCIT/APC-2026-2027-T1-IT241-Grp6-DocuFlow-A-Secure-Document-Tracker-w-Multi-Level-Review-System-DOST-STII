import FieldError from '@/Components/FieldError';
import FilterSelect from '@/Components/FilterSelect';
import { Badge } from '@/Components/ui/badge';
import { Button } from '@/Components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/Components/ui/card';
import { Checkbox } from '@/Components/ui/checkbox';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/Components/ui/dialog';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '@/Components/ui/sheet';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/Components/ui/table';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/Components/ui/tabs';
import { Textarea } from '@/Components/ui/textarea';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { formatDate, formatDateTime } from '@/lib/format';
import { cn } from '@/lib/utils';
import { Head, router, useForm, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { ConfirmDialog } from './Users/StatusDialogs';

const LEVELS = { 1: 'Level 1', 2: 'Level 2', 3: 'Level 3' };

function DataTable({ columns, rows, empty, renderRow }) {
    return (
        <Card className="gap-0 py-0">
            <Table className="text-[13px]">
                <TableHeader className="bg-muted/50">
                    <TableRow className="hover:bg-transparent">
                        {columns.map((column, i) => (
                            <TableHead
                                key={column || `col-${i}`}
                                className={cn('h-9 text-xs font-medium text-muted-foreground', i === 0 && 'pl-4', i === columns.length - 1 && 'pr-4')}
                            >
                                {column}
                            </TableHead>
                        ))}
                    </TableRow>
                </TableHeader>
                <TableBody>
                    {rows.length === 0 ? (
                        <TableRow className="hover:bg-transparent">
                            <TableCell colSpan={columns.length} className="h-32 text-center">
                                <span className="text-muted-foreground">{empty}</span>
                            </TableCell>
                        </TableRow>
                    ) : (
                        rows.map(renderRow)
                    )}
                </TableBody>
            </Table>
        </Card>
    );
}

/**
 * One pending entry: its details, with Approve, Edit and Reject. Edit makes
 * the text editable; Approve then saves it.
 */
function PendingEntry({ entry, open, onOpenChange }) {
    const { data, setData, post, processing, errors, transform } = useForm({ knowledge_text: entry.text });
    const [editing, setEditing] = useState(false);
    const done = { preserveScroll: true, onSuccess: () => onOpenChange(false) };

    function approve() {
        transform((form) => (editing ? form : {}));
        post(route('ai-knowledge.approve', entry.id), done);
    }

    return (
        <Sheet open={open} onOpenChange={onOpenChange}>
            <SheetContent className="w-full gap-0 sm:max-w-lg">
                <SheetHeader>
                    <SheetTitle>{entry.entry_type}</SheetTitle>
                    <SheetDescription>{formatDateTime(entry.created_at)}</SheetDescription>
                </SheetHeader>
                <div className="space-y-5 overflow-y-auto px-4 pb-6">
                    <dl className="grid grid-cols-[8rem_1fr] gap-x-3 gap-y-2 text-[13px]">
                        <dt className="text-muted-foreground">Document type</dt>
                        <dd>{entry.document_type}</dd>
                        <dt className="text-muted-foreground">Reviewer</dt>
                        <dd>{entry.reviewer ?? '—'}</dd>
                        <dt className="text-muted-foreground">Review level</dt>
                        <dd>{LEVELS[entry.review_level]}</dd>
                    </dl>

                    {entry.original && (
                        <div className="grid gap-3 sm:grid-cols-2">
                            <div>
                                <p className="mb-1 text-xs text-muted-foreground">AI suggestion</p>
                                <p className="text-[13px] whitespace-pre-line">{entry.original}</p>
                            </div>
                            <div>
                                <p className="mb-1 text-xs text-muted-foreground">Reviewer's version</p>
                                <p className="text-[13px] whitespace-pre-line">{entry.modified}</p>
                            </div>
                        </div>
                    )}

                    <div className="grid gap-2">
                        <Label htmlFor="entry-text">Text</Label>
                        {editing ? (
                            <Textarea
                                id="entry-text"
                                rows={8}
                                value={data.knowledge_text}
                                onChange={(e) => setData('knowledge_text', e.target.value)}
                                aria-invalid={!!errors.knowledge_text}
                            />
                        ) : (
                            <p id="entry-text" className="text-[13px] whitespace-pre-line">
                                {entry.text}
                            </p>
                        )}
                        <FieldError message={errors.knowledge_text} />
                    </div>

                    <div className="flex flex-wrap gap-2">
                        <Button
                            variant="approve"
                            disabled={processing || (editing && !data.knowledge_text.trim())}
                            onClick={approve}
                        >
                            Approve
                        </Button>
                        {!editing && (
                            <Button variant="outline" onClick={() => setEditing(true)}>
                                Edit
                            </Button>
                        )}
                        <Button variant="return" disabled={processing} onClick={() => post(route('ai-knowledge.reject', entry.id), done)}>
                            Reject
                        </Button>
                    </div>
                </div>
            </SheetContent>
        </Sheet>
    );
}

function PendingReview({ pending, documentTypes, entryTypes }) {
    const [filters, setFilters] = useState({});
    const [selected, setSelected] = useState(null);
    const rows = pending.filter(
        (e) =>
            (!filters.type || e.document_type === filters.type) &&
            (!filters.level || String(e.review_level) === filters.level) &&
            (!filters.entry || e.entry_type === filters.entry),
    );

    return (
        <div className="space-y-4">
            <div className="flex flex-wrap items-end gap-3">
                <div className="w-48">
                    <FilterSelect id="pending-type" label="Document type" value={filters.type} anyLabel="All types"
                        onChange={(v) => setFilters({ ...filters, type: v })} options={Object.fromEntries(documentTypes.map((t) => [t, t]))} />
                </div>
                <div className="w-40">
                    <FilterSelect id="pending-level" label="Review level" value={filters.level} anyLabel="All levels"
                        onChange={(v) => setFilters({ ...filters, level: v })} options={LEVELS} />
                </div>
                <div className="w-52">
                    <FilterSelect id="pending-entry" label="Entry type" value={filters.entry} anyLabel="All entry types"
                        onChange={(v) => setFilters({ ...filters, entry: v })} options={Object.fromEntries(entryTypes.map((t) => [t, t]))} />
                </div>
            </div>
            <DataTable
                columns={['Entry type', 'Text', 'Document type', 'Reviewer', 'Review level', 'Date']}
                rows={rows}
                empty={pending.length === 0 ? 'No pending entries.' : 'No records found.'}
                renderRow={(entry) => (
                    <TableRow key={entry.id} tabIndex={0} className="cursor-pointer" onClick={() => setSelected(entry)}
                        onKeyDown={(e) => e.key === 'Enter' && setSelected(entry)}>
                        <TableCell className="pl-4 whitespace-nowrap">{entry.entry_type}</TableCell>
                        <TableCell className="max-w-md truncate">{entry.text}</TableCell>
                        <TableCell>{entry.document_type}</TableCell>
                        <TableCell>{entry.reviewer ?? '—'}</TableCell>
                        <TableCell>{LEVELS[entry.review_level]}</TableCell>
                        <TableCell className="pr-4 whitespace-nowrap tabular-nums">{formatDate(entry.created_at)}</TableCell>
                    </TableRow>
                )}
            />
            {selected && <PendingEntry key={selected.id} entry={selected} open onOpenChange={() => setSelected(null)} />}
        </div>
    );
}

function EditEntryDialog({ entry, open, onOpenChange }) {
    const { data, setData, put, processing, errors } = useForm({ knowledge_text: entry.text });

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent>
                <form
                    noValidate
                    className="grid gap-4"
                    onSubmit={(e) => {
                        e.preventDefault();
                        put(route('ai-knowledge.update', entry.id), { preserveScroll: true, onSuccess: () => onOpenChange(false) });
                    }}
                >
                    <DialogHeader>
                        <DialogTitle>Edit</DialogTitle>
                        <DialogDescription>
                            {entry.document_type} · {LEVELS[entry.review_level]}
                        </DialogDescription>
                    </DialogHeader>
                    <div className="grid gap-2">
                        <Label htmlFor="knowledge-text">Text</Label>
                        <Textarea id="knowledge-text" rows={8} value={data.knowledge_text}
                            onChange={(e) => setData('knowledge_text', e.target.value)} aria-invalid={!!errors.knowledge_text} />
                        <FieldError message={errors.knowledge_text} />
                    </div>
                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={() => onOpenChange(false)}>
                            Cancel
                        </Button>
                        <Button type="submit" disabled={processing || !data.knowledge_text.trim()}>
                            Save
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

function KnowledgeBase({ knowledge, documentTypes }) {
    const [filters, setFilters] = useState({});
    const [editing, setEditing] = useState(null);
    const keyword = (filters.search ?? '').trim().toLowerCase();
    const rows = knowledge.filter(
        (e) =>
            (!filters.type || e.document_type === filters.type) &&
            (!filters.level || String(e.review_level) === filters.level) &&
            (!keyword || e.text.toLowerCase().includes(keyword)),
    );

    return (
        <div className="space-y-4">
            <div className="flex flex-wrap items-end gap-3">
                <div className="grid w-64 gap-1.5">
                    <Label htmlFor="knowledge-search" className="text-xs text-muted-foreground">
                        Keyword
                    </Label>
                    <Input id="knowledge-search" value={filters.search ?? ''} onChange={(e) => setFilters({ ...filters, search: e.target.value })} />
                </div>
                <div className="w-48">
                    <FilterSelect id="knowledge-type" label="Document type" value={filters.type} anyLabel="All types"
                        onChange={(v) => setFilters({ ...filters, type: v })} options={Object.fromEntries(documentTypes.map((t) => [t, t]))} />
                </div>
                <div className="w-40">
                    <FilterSelect id="knowledge-level" label="Review level" value={filters.level} anyLabel="All levels"
                        onChange={(v) => setFilters({ ...filters, level: v })} options={LEVELS} />
                </div>
            </div>
            <DataTable
                columns={['Text', 'Document type', 'Review level', 'Source', 'Date approved', 'Approved by', 'Status', '']}
                rows={rows}
                empty="No records found."
                renderRow={(entry) => (
                    <TableRow key={entry.id}>
                        <TableCell className="max-w-md pl-4 whitespace-normal">{entry.text}</TableCell>
                        <TableCell>{entry.document_type}</TableCell>
                        <TableCell>{LEVELS[entry.review_level]}</TableCell>
                        <TableCell>{entry.source}</TableCell>
                        <TableCell className="whitespace-nowrap tabular-nums">{entry.decided_at ? formatDate(entry.decided_at) : '—'}</TableCell>
                        <TableCell>{entry.decided_by ?? '—'}</TableCell>
                        <TableCell>
                            <Badge variant={entry.status === 'Active' ? 'secondary' : 'outline'}>{entry.status}</Badge>
                        </TableCell>
                        <TableCell className="pr-4">
                            <div className="flex justify-end gap-1">
                                <Button variant="ghost" size="sm" onClick={() => setEditing(entry)}>
                                    Edit
                                </Button>
                                <Button variant="ghost" size="sm" onClick={() =>
                                    router.post(route(entry.status === 'Active' ? 'ai-knowledge.disable' : 'ai-knowledge.enable', entry.id), {}, { preserveScroll: true })}>
                                    {entry.status === 'Active' ? 'Disable' : 'Enable'}
                                </Button>
                            </div>
                        </TableCell>
                    </TableRow>
                )}
            />
            {editing && <EditEntryDialog key={editing.id} entry={editing} open onOpenChange={() => setEditing(null)} />}
        </div>
    );
}

function Configuration({ settings, summary }) {
    const { errors } = usePage().props;
    const form = useForm({ types: settings.types.filter((t) => t.enabled).map((t) => t.id) });
    const [turningOff, setTurningOff] = useState(false);
    const toggle = (id, checked) => form.setData('types', checked ? [...form.data.types, id] : form.data.types.filter((t) => t !== id));

    return (
        <div className="grid gap-4 lg:grid-cols-2">
            <Card>
                <CardHeader>
                    <CardTitle className="flex items-center gap-2 text-sm font-semibold">
                        AI Assistant
                        <Badge variant={settings.is_enabled ? 'secondary' : 'outline'}>{settings.is_enabled ? 'On' : 'Off'}</Badge>
                    </CardTitle>
                </CardHeader>
                <CardContent className="space-y-4">
                    {settings.is_enabled ? (
                        <Button variant="outline" onClick={() => setTurningOff(true)}>
                            Turn Off
                        </Button>
                    ) : (
                        <Button onClick={() => router.post(route('ai-settings.turn-on'), {}, { preserveScroll: true })}>Turn On</Button>
                    )}
                    <FieldError message={errors.ai} />

                    <form
                        className="grid gap-2.5"
                        onSubmit={(e) => {
                            e.preventDefault();
                            form.post(route('ai-settings.types'), { preserveScroll: true });
                        }}
                    >
                        {settings.types.map((type) => (
                            <div key={type.id} className="flex items-center gap-2.5">
                                <Checkbox id={`type-${type.id}`} checked={form.data.types.includes(type.id)}
                                    onCheckedChange={(checked) => toggle(type.id, Boolean(checked))} />
                                <Label htmlFor={`type-${type.id}`} className="font-normal">
                                    {type.name}
                                </Label>
                            </div>
                        ))}
                        <FieldError message={form.errors.types ?? errors.types} />
                        <div>
                            <Button type="submit" variant="outline" disabled={form.processing}>
                                Save
                            </Button>
                        </div>
                    </form>
                </CardContent>
            </Card>

            <DataTable
                columns={['Document type', 'Accepted', 'Modified', 'Disregarded', 'Flagged']}
                rows={summary}
                empty="No records found."
                renderRow={(row) => (
                    <TableRow key={row.name}>
                        <TableCell className="pl-4">{row.name}</TableCell>
                        <TableCell className="tabular-nums">{row.accepted}</TableCell>
                        <TableCell className="tabular-nums">{row.modified}</TableCell>
                        <TableCell className="tabular-nums">{row.disregarded}</TableCell>
                        <TableCell className="pr-4 tabular-nums">{row.flagged}</TableCell>
                    </TableRow>
                )}
            />

            <ConfirmDialog
                open={turningOff}
                onOpenChange={setTurningOff}
                title="Turn off the AI Assistant? Documents submitted from now on will not get AI feedback. Documents already submitted keep theirs."
                confirmLabel="Turn Off"
                onConfirm={() => router.post(route('ai-settings.turn-off'), {}, { preserveScroll: true, onSuccess: () => setTurningOff(false) })}
            />
        </div>
    );
}

/**
 * UC-03.6 and UC-03.7: AI Settings. Pending Review, Knowledge Base and
 * Configuration.
 */
export default function AiSettings({ pending, knowledge, documentTypes, entryTypes, settings, summary }) {
    return (
        <AuthenticatedLayout title="AI Settings">
            <Head title="AI Settings" />

            <Tabs defaultValue="pending" className="gap-4">
                <TabsList>
                    <TabsTrigger value="pending">
                        Pending Review <span className="text-muted-foreground tabular-nums">{pending.length}</span>
                    </TabsTrigger>
                    <TabsTrigger value="knowledge">Knowledge Base</TabsTrigger>
                    <TabsTrigger value="configuration">Configuration</TabsTrigger>
                </TabsList>
                <TabsContent value="pending">
                    <PendingReview pending={pending} documentTypes={documentTypes.filter((t) => t !== 'Other')} entryTypes={entryTypes} />
                </TabsContent>
                <TabsContent value="knowledge">
                    <KnowledgeBase knowledge={knowledge} documentTypes={documentTypes.filter((t) => t !== 'Other')} />
                </TabsContent>
                <TabsContent value="configuration">
                    <Configuration settings={settings} summary={summary} />
                </TabsContent>
            </Tabs>
        </AuthenticatedLayout>
    );
}
