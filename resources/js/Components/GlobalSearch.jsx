import StatusBadge from '@/Components/StatusBadge';
import { Button } from '@/Components/ui/button';
import { Input } from '@/Components/ui/input';
import { Skeleton } from '@/Components/ui/skeleton';
import { formatDate } from '@/lib/format';
import { STATUS_LABELS } from '@/lib/status';
import { cn } from '@/lib/utils';
import { router, usePage } from '@inertiajs/react';
import axios from 'axios';
import { SearchIcon } from 'lucide-react';
import { useCallback, useEffect, useRef, useState } from 'react';

const EMPTY = { search: '', status: '', from: '', to: '' };
const RECENT_KEY = 'docuflow.recentSearches';

// Where "See all results" goes: the list that matches what the account can
// find. The Division Chief and the Super Admin search All Documents.
function listFor(role) {
    return ['l3', 'super_admin'].includes(role)
        ? { route: 'documents.all', component: 'Documents/All' }
        : { route: 'documents.index', component: 'Documents/Index' };
}

// Only the search box's own fields, from a list page's filters.
function ownFields(filters) {
    return Object.fromEntries(Object.keys(EMPTY).filter((key) => filters?.[key]).map((key) => [key, filters[key]]));
}

function readRecent() {
    try {
        return JSON.parse(window.localStorage.getItem(RECENT_KEY) ?? '[]');
    } catch {
        return [];
    }
}

function rememberSearch(term) {
    if (!term) return;
    try {
        const next = [term, ...readRecent().filter((t) => t !== term)].slice(0, 5);
        window.localStorage.setItem(RECENT_KEY, JSON.stringify(next));
    } catch {
        // Storage unavailable; recent searches just won't be kept.
    }
}

function params(values) {
    return Object.fromEntries(Object.entries(values).filter(([, v]) => v !== ''));
}

function FilterChip({ active, onClick, children }) {
    return (
        <button
            type="button"
            aria-pressed={active}
            onClick={onClick}
            className={cn(
                'h-7 rounded-full border px-3 text-xs font-medium whitespace-nowrap transition-colors focus-visible:ring-3 focus-visible:ring-ring/50 focus-visible:outline-none',
                active
                    ? 'border-primary bg-primary text-primary-foreground'
                    : 'border-border bg-background text-foreground hover:bg-muted',
            )}
        >
            {children}
        </button>
    );
}

function FilterRow({ label, children }) {
    return (
        <div className="grid gap-2 sm:grid-cols-[7rem_1fr] sm:items-start">
            <span className="pt-1.5 text-xs font-medium text-muted-foreground">{label}</span>
            <div className="flex flex-wrap items-center gap-1.5">{children}</div>
        </div>
    );
}

/**
 * Search box in the header, on every page. It finds documents by reference
 * number, type, description or submitter, within what the account can see.
 * The panel under it holds the filters (status, Date Submitted), quick
 * results (before anything is typed: the account's recent documents) and
 * recent searches. Enter or "See all results" opens the list with the
 * filters: My documents, or All Documents for the Division Chief and the
 * Super Admin. On that list itself, changes apply right away.
 */
export default function GlobalSearch() {
    const { component, props } = usePage();
    const list = listFor(props.auth.user.role);
    const onList = component === list.component;

    const [values, setValues] = useState(() => ({ ...EMPTY, ...(onList ? ownFields(props.filters) : {}) }));
    const [open, setOpen] = useState(false);
    const [results, setResults] = useState(null);
    const [resultsTitle, setResultsTitle] = useState('');
    const [recent, setRecent] = useState([]);
    const rootRef = useRef(null);
    const inputRef = useRef(null);
    const requestId = useRef(0);

    // Follow the list's filters when they change from the page (chips, Clear).
    const listFilters = onList ? JSON.stringify(props.filters) : null;
    useEffect(() => {
        if (listFilters !== null) {
            setValues({ ...EMPTY, ...ownFields(JSON.parse(listFilters)) });
        }
    }, [listFilters]);

    const hasFilters = Object.entries(values).some(([key, v]) => key !== 'search' && v !== '');

    // On All Documents, its own filters (month, type) stay; a date range
    // replaces a month.
    const pageFilters = onList ? props.filters : null;
    const applyToList = useCallback((next, { remember = false } = {}) => {
        if (remember) rememberSearch(next.search.trim());
        const kept = { ...(pageFilters ?? {}) };
        Object.keys(EMPTY).forEach((key) => delete kept[key]);
        if (next.from || next.to) delete kept.month;
        router.get(route(list.route), params({ ...kept, ...next }), {
            preserveState: true,
            preserveScroll: onList,
            replace: onList,
        });
    }, [onList, list.route, pageFilters]);

    function update(field, value) {
        const next = { ...values, [field]: values[field] === value ? '' : value };
        setValues(next);
        if (onList) applyToList(next);
    }

    function setField(field, value) {
        const next = { ...values, [field]: value };
        setValues(next);
        if (onList && field !== 'search') applyToList(next);
    }

    function seeAll() {
        setOpen(false);
        inputRef.current?.blur();
        applyToList(values, { remember: true });
    }

    function clearAll() {
        setValues(EMPTY);
        if (onList) applyToList(EMPTY);
    }

    // Typing on My documents updates the list after a short pause.
    const firstSearch = useRef(true);
    useEffect(() => {
        if (firstSearch.current) {
            firstSearch.current = false;
            return undefined;
        }
        if (!onList) return undefined;
        const timer = setTimeout(() => applyToList(values), 350);
        return () => clearTimeout(timer);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [values.search]);

    // Quick results while the panel is open.
    useEffect(() => {
        if (!open) return undefined;
        const id = ++requestId.current;
        const timer = setTimeout(() => {
            axios
                .get(route('documents.search'), { params: params(values) })
                .then(({ data }) => {
                    if (id !== requestId.current) return;
                    setResults(data.documents);
                    setResultsTitle(data.title);
                })
                .catch(() => id === requestId.current && setResults([]));
        }, 200);
        return () => clearTimeout(timer);
    }, [open, values]);

    useEffect(() => {
        if (open) setRecent(readRecent());
    }, [open]);

    // Close when clicking outside; Ctrl+K or "/" focuses the box.
    useEffect(() => {
        function onPointerDown(event) {
            if (rootRef.current && !rootRef.current.contains(event.target)) setOpen(false);
        }
        function onKeyDown(event) {
            const typing = ['INPUT', 'TEXTAREA', 'SELECT'].includes(document.activeElement?.tagName);
            if ((event.key === 'k' && (event.ctrlKey || event.metaKey)) || (event.key === '/' && !typing)) {
                event.preventDefault();
                inputRef.current?.focus();
                setOpen(true);
            }
        }
        document.addEventListener('pointerdown', onPointerDown);
        document.addEventListener('keydown', onKeyDown);
        return () => {
            document.removeEventListener('pointerdown', onPointerDown);
            document.removeEventListener('keydown', onKeyDown);
        };
    }, []);

    const query = values.search.trim();

    return (
        <div ref={rootRef} className="relative min-w-0 flex-1">
            <SearchIcon
                aria-hidden="true"
                className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
            />
            <Input
                ref={inputRef}
                type="search"
                role="combobox"
                aria-expanded={open}
                aria-controls="global-search-panel"
                aria-label="Search documents"
                placeholder="Search by reference number, type, description or submitter"
                value={values.search}
                onFocus={() => setOpen(true)}
                onChange={(e) => {
                    setField('search', e.target.value);
                    setOpen(true);
                }}
                onKeyDown={(e) => {
                    if (e.key === 'Enter') {
                        e.preventDefault();
                        seeAll();
                    } else if (e.key === 'Escape') {
                        setOpen(false);
                        e.currentTarget.blur();
                    }
                }}
                className="h-9 rounded-full bg-muted/60 pr-16 pl-9 shadow-none focus-visible:bg-background [&::-webkit-search-cancel-button]:hidden"
            />
            {hasFilters && !open && (
                <span className="pointer-events-none absolute top-1/2 right-12 size-1.5 -translate-y-1/2 rounded-full bg-primary" />
            )}
            <kbd className="pointer-events-none absolute top-1/2 right-3 hidden -translate-y-1/2 rounded border bg-background px-1.5 font-sans text-[10px] font-medium text-muted-foreground sm:block">
                Ctrl K
            </kbd>

            {open && (
                <div
                    id="global-search-panel"
                    className="absolute top-full right-0 left-0 z-50 mt-2 overflow-hidden rounded-xl bg-popover text-popover-foreground shadow-lg ring-1 ring-foreground/10"
                >
                    <div className="space-y-3 border-b p-4">
                        <FilterRow label="Status">
                            <FilterChip active={!values.status} onClick={() => setField('status', '')}>
                                All
                            </FilterChip>
                            {Object.entries(STATUS_LABELS).map(([value, label]) => (
                                <FilterChip
                                    key={value}
                                    active={values.status === value}
                                    onClick={() => update('status', value)}
                                >
                                    {label}
                                </FilterChip>
                            ))}
                        </FilterRow>

                        <FilterRow label="Date Submitted">
                            <Input
                                type="date"
                                aria-label="Date Submitted from"
                                value={values.from}
                                max={values.to || undefined}
                                onChange={(e) => setField('from', e.target.value)}
                                className="h-7 w-36 text-xs md:text-xs"
                            />
                            <span className="text-xs text-muted-foreground">to</span>
                            <Input
                                type="date"
                                aria-label="Date Submitted to"
                                value={values.to}
                                min={values.from || undefined}
                                onChange={(e) => setField('to', e.target.value)}
                                className="h-7 w-36 text-xs md:text-xs"
                            />
                        </FilterRow>
                    </div>

                    <div className="max-h-[min(22rem,50vh)] overflow-y-auto p-2">
                        {!query && !hasFilters && recent.length > 0 && (
                            <div className="mb-1">
                                <p className="px-2 py-1.5 text-xs font-medium text-muted-foreground">Recent searches</p>
                                {recent.map((term) => (
                                    <button
                                        key={term}
                                        type="button"
                                        onClick={() => setField('search', term)}
                                        className="flex w-full items-center rounded-md px-2 py-1.5 text-left text-sm hover:bg-muted"
                                    >
                                        {term}
                                    </button>
                                ))}
                            </div>
                        )}

                        <p className="px-2 py-1.5 text-xs font-medium text-muted-foreground">{resultsTitle}</p>
                        {results === null ? (
                            <div className="space-y-2 px-2 py-1">
                                <Skeleton className="h-9 w-full" />
                                <Skeleton className="h-9 w-full" />
                                <Skeleton className="h-9 w-4/5" />
                            </div>
                        ) : results.length === 0 ? (
                            <p className="px-2 py-6 text-center text-sm text-muted-foreground">No records found</p>
                        ) : (
                            results.map((doc) => (
                                <button
                                    key={doc.id}
                                    type="button"
                                    onClick={() => {
                                        setOpen(false);
                                        rememberSearch(query);
                                        router.visit(route('documents.show', doc.id));
                                    }}
                                    className="flex w-full items-center gap-3 rounded-md px-2 py-2 text-left hover:bg-muted"
                                >
                                    <span className="min-w-0 flex-1">
                                        <span className="block truncate text-sm font-medium">{doc.reference_number}</span>
                                        <span className="block truncate text-xs text-muted-foreground">
                                            {doc.document_type} · {formatDate(doc.submitted_at)}
                                        </span>
                                    </span>
                                    <StatusBadge status={doc.status} className="hidden sm:inline-flex" />
                                </button>
                            ))
                        )}
                    </div>

                    <div className="flex items-center justify-between gap-2 border-t bg-muted/40 px-3 py-2">
                        {hasFilters || query ? (
                            <Button variant="ghost" size="sm" onClick={clearAll}>
                                Clear
                            </Button>
                        ) : (
                            <span />
                        )}
                        <Button variant="ghost" size="sm" onClick={seeAll}>
                            See all results
                        </Button>
                    </div>
                </div>
            )}
        </div>
    );
}
