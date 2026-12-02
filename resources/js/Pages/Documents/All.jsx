import DocumentTable from '@/Components/DocumentTable';
import SummaryCards from '@/Components/SummaryCards';
import { dropdownProps, optionClassName } from '@/Components/SelectOptions';
import { Button } from '@/Components/ui/button';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/Components/ui/select';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, router, usePage } from '@inertiajs/react';
import { XIcon } from 'lucide-react';

// shadcn's Select can't hold an empty value, so "any" stands for no filter.
const ANY = 'any';

function FilterSelect({ id, label, value, onChange, anyLabel, options }) {
    return (
        <div className="grid gap-1.5">
            <Label htmlFor={id} className="text-xs text-muted-foreground">
                {label}
            </Label>
            <Select value={value || ANY} onValueChange={(next) => onChange(next === ANY ? '' : next)}>
                <SelectTrigger id={id} className="w-full">
                    <SelectValue />
                </SelectTrigger>
                <SelectContent {...dropdownProps}>
                    <SelectItem value={ANY} className={optionClassName}>
                        {anyLabel}
                    </SelectItem>
                    {Object.entries(options).map(([optionValue, optionLabel]) => (
                        <SelectItem key={optionValue} value={optionValue} className={optionClassName}>
                            {optionLabel}
                        </SelectItem>
                    ))}
                </SelectContent>
            </Select>
        </div>
    );
}

/**
 * Filters, applied as they change: a month or a Date Submitted range (one
 * replaces the other), the document type and the status. A search term from
 * the search box shows as a chip.
 */
function Filters({ filters, statusOptions, typeOptions, monthOptions }) {
    const apply = (next) => {
        const cleaned = Object.fromEntries(Object.entries(next).filter(([, value]) => value));
        router.get(route('documents.all'), cleaned, { preserveState: true, preserveScroll: true, replace: true });
    };
    const set = (field, value) => {
        const next = { ...filters, [field]: value };
        if (field === 'month' && value) {
            delete next.from;
            delete next.to;
        }
        if ((field === 'from' || field === 'to') && value) delete next.month;
        apply(next);
    };
    const filtering = Object.keys(filters).length > 0;

    return (
        <div className="flex flex-wrap items-end gap-3">
            <div className="w-44">
                <FilterSelect
                    id="filter-month"
                    label="Month"
                    value={filters.month}
                    onChange={(value) => set('month', value)}
                    anyLabel="Any month"
                    options={monthOptions}
                />
            </div>
            <div className="grid w-40 gap-1.5">
                <Label htmlFor="filter-from" className="text-xs text-muted-foreground">
                    Submitted from
                </Label>
                <Input id="filter-from" type="date" value={filters.from ?? ''} onChange={(e) => set('from', e.target.value)} />
            </div>
            <div className="grid w-40 gap-1.5">
                <Label htmlFor="filter-to" className="text-xs text-muted-foreground">
                    Submitted to
                </Label>
                <Input id="filter-to" type="date" value={filters.to ?? ''} onChange={(e) => set('to', e.target.value)} />
            </div>
            <div className="w-44">
                <FilterSelect
                    id="filter-type"
                    label="Document type"
                    value={filters.type}
                    onChange={(value) => set('type', value)}
                    anyLabel="All types"
                    options={Object.fromEntries(typeOptions.map((type) => [type, type]))}
                />
            </div>
            <div className="w-52">
                <FilterSelect
                    id="filter-status"
                    label="Status"
                    value={filters.status}
                    onChange={(value) => set('status', value)}
                    anyLabel="All statuses"
                    options={Object.fromEntries(statusOptions.map((status) => [status, status]))}
                />
            </div>
            {filters.search && (
                <span className="inline-flex h-9 items-center gap-1 rounded-full border bg-background pr-1 pl-3 text-xs font-medium">
                    “{filters.search}”
                    <button
                        type="button"
                        aria-label={`Remove search ${filters.search}`}
                        onClick={() => set('search', '')}
                        className="flex size-6 items-center justify-center rounded-full text-muted-foreground hover:bg-muted hover:text-foreground"
                    >
                        <XIcon aria-hidden="true" className="size-3" />
                    </button>
                </span>
            )}
            {filtering && (
                <Button variant="outline" onClick={() => apply({})}>
                    Clear
                </Button>
            )}
        </div>
    );
}

/**
 * All Documents. Division Chief (L3): counts over every document, a list of
 * the documents that reached Level 3. Super Admin: counts and the list of
 * every document.
 */
export default function All({ summary, documents, filters, statusOptions, typeOptions, monthOptions }) {
    const { auth } = usePage().props;
    const filtering = Object.keys(filters).length > 0;
    const isDivisionChief = auth.user.role === 'Division Chief';

    return (
        <AuthenticatedLayout title="All Documents">
            <Head title="All Documents" />

            <div className="space-y-6">
                <Filters
                    filters={filters}
                    statusOptions={statusOptions}
                    typeOptions={typeOptions}
                    monthOptions={monthOptions}
                />

                <SummaryCards groups={summary} />

                <section className="space-y-2">
                    <h2 className="text-sm font-semibold">
                        {isDivisionChief ? 'Documents that reached Level 3' : 'Documents'}
                        <span className="ml-2 font-normal text-muted-foreground tabular-nums">{documents.length}</span>
                    </h2>
                    <DocumentTable documents={documents} emptyMessage={filtering ? 'No records found' : 'No documents yet.'} />
                </section>
            </div>
        </AuthenticatedLayout>
    );
}
