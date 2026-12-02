import FilterSelect from '@/Components/FilterSelect';
import SummaryCards from '@/Components/SummaryCards';
import { Badge } from '@/Components/ui/badge';
import { Button } from '@/Components/ui/button';
import { Card } from '@/Components/ui/card';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/Components/ui/dropdown-menu';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/Components/ui/table';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { formatDateTime } from '@/lib/format';
import { cn } from '@/lib/utils';
import { Head, router } from '@inertiajs/react';
import { EllipsisIcon, UserPlusIcon } from 'lucide-react';
import { useState } from 'react';
import { AddAccountDialog, EditAccountDialog } from './AccountDialogs';
import { AssignOicDialog, EndOicDialog } from './OicDialogs';
import RoleDialog from './RoleDialog';
import { DisableDialog, ReactivateDialog } from './StatusDialogs';

const COLUMNS = ['Full name', 'Email address', 'Role', 'Status', 'Last login', ''];

function apply(filters) {
    const cleaned = Object.fromEntries(Object.entries(filters).filter(([, value]) => value));
    router.get(route('users.index'), cleaned, { preserveState: true, preserveScroll: true, replace: true });
}

function Filters({ filters, roleOptions }) {
    const [search, setSearch] = useState(filters.search ?? '');
    const set = (field, value) => apply({ ...filters, [field]: value });

    return (
        <div className="flex flex-wrap items-end gap-3">
            <form
                className="grid w-64 gap-1.5"
                onSubmit={(e) => {
                    e.preventDefault();
                    set('search', search.trim());
                }}
            >
                <Label htmlFor="filter-search" className="text-xs text-muted-foreground">
                    Name or email
                </Label>
                <Input
                    id="filter-search"
                    value={search}
                    onChange={(e) => setSearch(e.target.value)}
                    onBlur={() => search.trim() !== (filters.search ?? '') && set('search', search.trim())}
                />
            </form>
            <div className="w-56">
                <FilterSelect
                    id="filter-role"
                    label="Role"
                    value={filters.role}
                    onChange={(value) => set('role', value)}
                    anyLabel="All roles"
                    options={roleOptions}
                />
            </div>
            <div className="w-40">
                <FilterSelect
                    id="filter-status"
                    label="Status"
                    value={filters.status}
                    onChange={(value) => set('status', value)}
                    anyLabel="All statuses"
                    options={{ Active: 'Active', Disabled: 'Disabled' }}
                />
            </div>
            {Object.keys(filters).length > 0 && (
                <Button
                    variant="outline"
                    onClick={() => {
                        setSearch('');
                        apply({});
                    }}
                >
                    Clear
                </Button>
            )}
        </div>
    );
}

export function AccountStatus({ status }) {
    return (
        <Badge
            className={cn(
                'font-semibold',
                status === 'Active' ? 'bg-status-approved-bg text-status-approved' : 'bg-status-returned-bg text-status-returned',
            )}
        >
            {status}
        </Badge>
    );
}

/**
 * The row's actions. Super Admin accounts have none.
 */
function RowActions({ user, open }) {
    if (user.is_super_admin) return null;

    return (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <Button variant="ghost" size="icon" aria-label={`Actions for ${user.name}`}>
                    <EllipsisIcon aria-hidden="true" />
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end">
                <DropdownMenuItem onSelect={() => open('edit', user)}>Edit</DropdownMenuItem>
                <DropdownMenuItem onSelect={() => open('role', user)}>Change Role</DropdownMenuItem>
                {user.status === 'Active' ? (
                    <DropdownMenuItem onSelect={() => open('disable', user)}>Disable</DropdownMenuItem>
                ) : (
                    <DropdownMenuItem onSelect={() => open('reactivate', user)}>Reactivate</DropdownMenuItem>
                )}
                {user.status === 'Active' && user.review_level && !user.oic_for && (
                    user.oic ? (
                        <DropdownMenuItem onSelect={() => open('end-oic', user)}>End OIC Period</DropdownMenuItem>
                    ) : (
                        <DropdownMenuItem onSelect={() => open('oic', user)}>Assign OIC</DropdownMenuItem>
                    )
                )}
            </DropdownMenuContent>
        </DropdownMenu>
    );
}

/**
 * UC-03.2 User Accounts: active accounts per role and disabled accounts,
 * the list with search and filters, Add Account, and each row's actions.
 */
export default function Index({ summary, users, filters, roleOptions, addableRoles, divisionChief }) {
    const [adding, setAdding] = useState(false);
    // The open row action: { type: 'edit' | ..., user }.
    const [action, setAction] = useState(null);
    const open = (type, user) => setAction({ type, user });
    const close = () => setAction(null);

    return (
        <AuthenticatedLayout
            title="User Accounts"
            actions={
                <Button onClick={() => setAdding(true)}>
                    <UserPlusIcon data-icon="inline-start" aria-hidden="true" />
                    Add Account
                </Button>
            }
        >
            <Head title="User Accounts" />

            <div className="space-y-5">
                <SummaryCards groups={summary} />
                <Filters filters={filters} roleOptions={roleOptions} />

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
                            {users.length === 0 ? (
                                <TableRow className="hover:bg-transparent">
                                    <TableCell colSpan={COLUMNS.length} className="h-40 text-center">
                                        <span className="text-muted-foreground">No records found.</span>
                                    </TableCell>
                                </TableRow>
                            ) : (
                                users.map((user) => (
                                    <TableRow key={user.id}>
                                        <TableCell className="pl-4">
                                            <span className="font-medium">{user.name}</span>
                                            {user.oic && <span className="block text-xs text-muted-foreground">OIC: {user.oic}</span>}
                                            {user.oic_for && (
                                                <span className="block text-xs text-muted-foreground">OIC for {user.oic_for}</span>
                                            )}
                                        </TableCell>
                                        <TableCell>{user.email}</TableCell>
                                        <TableCell className="text-muted-foreground">
                                            {user.super_admin_type ? `${user.super_admin_type} ${user.role_label}` : user.role_label}
                                        </TableCell>
                                        <TableCell>
                                            <AccountStatus status={user.status} />
                                        </TableCell>
                                        <TableCell className="whitespace-nowrap tabular-nums">
                                            {user.last_login_at ? formatDateTime(user.last_login_at) : 'Never'}
                                        </TableCell>
                                        <TableCell className="pr-4 text-right">
                                            <RowActions user={user} open={open} />
                                        </TableCell>
                                    </TableRow>
                                ))
                            )}
                        </TableBody>
                    </Table>
                </Card>
            </div>

            <AddAccountDialog open={adding} onOpenChange={setAdding} roles={addableRoles} divisionChief={divisionChief} />
            {action?.type === 'edit' && <EditAccountDialog key={action.user.id} user={action.user} open onOpenChange={close} />}
            {action?.type === 'role' && (
                <RoleDialog key={action.user.id} user={action.user} roles={addableRoles} divisionChief={divisionChief} open onOpenChange={close} />
            )}
            {action?.type === 'oic' && <AssignOicDialog key={action.user.id} user={action.user} open onOpenChange={close} />}
            {action?.type === 'end-oic' && <EndOicDialog key={action.user.id} user={action.user} open onOpenChange={close} />}
            {action?.type === 'disable' && <DisableDialog key={action.user.id} user={action.user} open onOpenChange={close} />}
            {action?.type === 'reactivate' && (
                <ReactivateDialog key={action.user.id} user={action.user} divisionChief={divisionChief} open onOpenChange={close} />
            )}
        </AuthenticatedLayout>
    );
}
