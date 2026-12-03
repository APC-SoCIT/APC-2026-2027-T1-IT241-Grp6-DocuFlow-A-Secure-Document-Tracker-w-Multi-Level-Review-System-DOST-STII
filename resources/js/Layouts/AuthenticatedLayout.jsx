import GlobalSearch from '@/Components/GlobalSearch';
import NotificationsBell from '@/Components/NotificationsBell';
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
import { Avatar, AvatarFallback, AvatarImage } from '@/Components/ui/avatar';
import { Button } from '@/Components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/Components/ui/dropdown-menu';
import {
    Sidebar,
    SidebarContent,
    SidebarFooter,
    SidebarGroup,
    SidebarGroupContent,
    SidebarHeader,
    SidebarInset,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
    SidebarProvider,
    SidebarRail,
    SidebarTrigger,
    useSidebar,
} from '@/Components/ui/sidebar';
import { Toaster } from '@/Components/ui/sonner';
import { TooltipProvider } from '@/Components/ui/tooltip';
import { goBack } from '@/lib/navigation';
import { cn } from '@/lib/utils';
import { Link, router, usePage } from '@inertiajs/react';
import {
    ArrowLeftIcon,
    CalendarDaysIcon,
    ChevronsUpDownIcon,
    ClipboardCheckIcon,
    FilePlusIcon,
    FilesIcon,
    FolderOpenIcon,
    LogOutIcon,
    PanelLeftCloseIcon,
    PanelLeftOpenIcon,
    ScrollTextIcon,
    SettingsIcon,
    UserIcon,
    UsersIcon,
} from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { toast } from 'sonner';

// Stored once for the whole app, so the rail keeps its state across pages.
const SIDEBAR_STORAGE_KEY = 'docuflow.sidebar.expanded';

// Each sidebar section. Which ones a role sees, and in what order, comes
// from the server (the shared `navigation` prop). Notifications are in the
// bell for everyone.
const NAV_ITEMS = {
    'reviews.index': { label: 'Review queue', icon: ClipboardCheckIcon },
    'documents.index': { label: 'My documents', icon: FolderOpenIcon },
    'documents.create': { label: 'Submit document', icon: FilePlusIcon },
    'documents.all': { label: 'All Documents', icon: FilesIcon },
    'audit-trail.index': { label: 'Audit Trail', icon: ScrollTextIcon },
    'users.index': { label: 'User Accounts', icon: UsersIcon },
    'holiday-calendar.index': { label: 'Holiday Calendar', icon: CalendarDaysIcon },
    'ai-settings.index': { label: 'AI Settings', icon: SettingsIcon },
};

// The kinds of flash messages the server sends, each with its own toast style.
const FLASH_TYPES = ['success', 'info', 'error'];

function readSidebarExpanded() {
    try {
        return window.localStorage.getItem(SIDEBAR_STORAGE_KEY) === '1';
    } catch {
        return false;
    }
}

function initials(name) {
    return name
        .split(/\s+/)
        .filter(Boolean)
        .slice(0, 2)
        .map((part) => part[0].toUpperCase())
        .join('');
}

function AppSidebar({ user, navigation }) {
    const { open, isMobile, toggleSidebar } = useSidebar();
    const [confirmingLogOut, setConfirmingLogOut] = useState(false);

    return (
        <Sidebar collapsible="icon" className="border-r-0!">
            <SidebarHeader className="h-14 justify-center border-b border-sidebar-border">
                <SidebarMenu>
                    <SidebarMenuItem>
                        <SidebarMenuButton
                            asChild
                            className="h-10 p-1 hover:bg-transparent active:bg-transparent group-data-[collapsible=icon]:p-0!"
                        >
                            <Link href={route('dashboard')}>
                                {/* A white tile keeps the logo's black parts visible on the blue. */}
                                <img
                                    src="/images/stii-logo.svg"
                                    alt="DOST-STII logo"
                                    className="size-8 shrink-0 rounded-md bg-white object-contain p-1"
                                />
                                <span className="font-heading text-[15px] font-semibold tracking-tight">DocuFlow</span>
                            </Link>
                        </SidebarMenuButton>
                    </SidebarMenuItem>
                </SidebarMenu>
            </SidebarHeader>

            <SidebarContent>
                <SidebarGroup>
                    <SidebarGroupContent>
                        <SidebarMenu className="gap-0.5">
                            {navigation
                                .filter((name) => NAV_ITEMS[name])
                                .map((name) => {
                                    const { label, icon: Icon } = NAV_ITEMS[name];

                                    return (
                                        <SidebarMenuItem key={name}>
                                            <SidebarMenuButton
                                                asChild
                                                isActive={route().current(name)}
                                                tooltip={label}
                                                className="h-9 text-[13px] data-active:bg-sidebar-primary data-active:text-sidebar-primary-foreground data-active:hover:bg-sidebar-primary data-active:hover:text-sidebar-primary-foreground data-active:active:bg-sidebar-primary data-active:active:text-sidebar-primary-foreground"
                                            >
                                                <Link href={route(name)}>
                                                    <Icon aria-hidden="true" />
                                                    <span>{label}</span>
                                                </Link>
                                            </SidebarMenuButton>
                                        </SidebarMenuItem>
                                    );
                                })}
                        </SidebarMenu>
                    </SidebarGroupContent>
                </SidebarGroup>
            </SidebarContent>

            <SidebarFooter className="gap-1 border-t border-sidebar-border">
                <SidebarMenu>
                    <SidebarMenuItem>
                        <DropdownMenu>
                            <DropdownMenuTrigger asChild>
                                <SidebarMenuButton
                                    size="lg"
                                    tooltip={`${user.name} · ${user.role_label}`}
                                    className="h-11 data-[state=open]:bg-sidebar-accent"
                                >
                                    <Avatar className="size-7">
                                        {user.profile_photo_url && (
                                            <AvatarImage
                                                src={user.profile_photo_url}
                                                alt=""
                                                referrerPolicy="no-referrer"
                                            />
                                        )}
                                        <AvatarFallback className="bg-sidebar-primary text-[11px] font-medium text-sidebar-primary-foreground">
                                            {initials(user.name)}
                                        </AvatarFallback>
                                    </Avatar>
                                    <div className="grid flex-1 text-left leading-tight">
                                        <span className="truncate text-[13px] font-medium">{user.name}</span>
                                        <span className="truncate text-[11px]">
                                            {user.role_label}
                                        </span>
                                    </div>
                                    <ChevronsUpDownIcon className="ml-auto" aria-hidden="true" />
                                </SidebarMenuButton>
                            </DropdownMenuTrigger>
                            <DropdownMenuContent
                                side={isMobile ? 'top' : 'right'}
                                align="end"
                                sideOffset={8}
                                className="w-64 p-1.5"
                            >
                                <DropdownMenuLabel className="flex items-center gap-3 px-2 py-2 font-normal text-foreground">
                                    <Avatar className="size-9 rounded-lg">
                                        {user.profile_photo_url && (
                                            <AvatarImage
                                                src={user.profile_photo_url}
                                                alt=""
                                                className="rounded-lg"
                                                referrerPolicy="no-referrer"
                                            />
                                        )}
                                        <AvatarFallback className="rounded-lg bg-muted text-xs font-medium">
                                            {initials(user.name)}
                                        </AvatarFallback>
                                    </Avatar>
                                    <div className="grid min-w-0 leading-tight">
                                        <span className="truncate text-sm font-medium">{user.name}</span>
                                        <span className="truncate text-xs text-muted-foreground">
                                            {user.role_label}
                                        </span>
                                    </div>
                                </DropdownMenuLabel>
                                <DropdownMenuSeparator />
                                <DropdownMenuItem className="gap-2.5 px-2 py-1.5" asChild>
                                    <Link href={route('profile')}>
                                        <UserIcon aria-hidden="true" />
                                        View Profile
                                    </Link>
                                </DropdownMenuItem>
                                <DropdownMenuItem
                                    className="gap-2.5 px-2 py-1.5"
                                    onSelect={() => setConfirmingLogOut(true)}
                                >
                                    <LogOutIcon aria-hidden="true" />
                                    Log Out
                                </DropdownMenuItem>
                            </DropdownMenuContent>
                        </DropdownMenu>

                        <AlertDialog open={confirmingLogOut} onOpenChange={setConfirmingLogOut}>
                            <AlertDialogContent>
                                <AlertDialogHeader>
                                    <AlertDialogTitle>Are you sure you want to log out?</AlertDialogTitle>
                                    <AlertDialogDescription>
                                        You'll need to log in again to use DocuFlow.
                                    </AlertDialogDescription>
                                </AlertDialogHeader>
                                <AlertDialogFooter>
                                    <AlertDialogCancel>Cancel</AlertDialogCancel>
                                    <AlertDialogAction onClick={() => router.post(route('logout'))}>
                                        Log Out
                                    </AlertDialogAction>
                                </AlertDialogFooter>
                            </AlertDialogContent>
                        </AlertDialog>
                    </SidebarMenuItem>

                    {/* Desktop only: on phones the sidebar is a slide-over menu. */}
                    {!isMobile && (
                        <SidebarMenuItem>
                            <SidebarMenuButton
                                onClick={toggleSidebar}
                                aria-expanded={open}
                                tooltip="Expand sidebar"
                                className="h-8 text-[13px]"
                            >
                                {open ? (
                                    <PanelLeftCloseIcon aria-hidden="true" />
                                ) : (
                                    <PanelLeftOpenIcon aria-hidden="true" />
                                )}
                                <span>{open ? 'Collapse sidebar' : 'Expand sidebar'}</span>
                            </SidebarMenuButton>
                        </SidebarMenuItem>
                    )}
                </SidebarMenu>
            </SidebarFooter>
            <SidebarRail />
        </Sidebar>
    );
}

/**
 * App shell: collapsible sidebar (state remembered across the app), a top
 * bar with the global search and notifications in the middle, and a page
 * header: the Back button and the page's actions on top, the title below
 * (pages without Back show their actions on the title row instead).
 * Both bars stay fixed while the page scrolls; their combined height is
 * published as the CSS variable --header-offset for sticky page content.
 * Flash messages (success, info, error) are shown as toasts.
 *
 * back: { fallback: url } — goes to the previous page in the app, or to
 * `fallback` when there is none.
 * surface: true for pages without cards (forms), so they sit on the plain
 * page background.
 */
export default function AuthenticatedLayout({ title, description, actions, back, surface = false, children, className }) {
    const { auth, flash, navigation, unreadNotifications } = usePage().props;
    const [expanded, setExpanded] = useState(readSidebarExpanded);
    const headerRef = useRef(null);

    // Keep --header-offset equal to the top bar plus the page header.
    useEffect(() => {
        const header = headerRef.current;
        if (!header || typeof ResizeObserver === 'undefined') return undefined;
        const update = () =>
            window.document.documentElement.style.setProperty(
                '--header-offset',
                `${header.getBoundingClientRect().bottom}px`,
            );
        const observer = new ResizeObserver(update);
        observer.observe(header);
        update();
        return () => observer.disconnect();
    }, []);

    useEffect(() => {
        try {
            window.localStorage.setItem(SIDEBAR_STORAGE_KEY, expanded ? '1' : '0');
        } catch {
            // Storage unavailable (e.g. private mode); state just won't persist.
        }
    }, [expanded]);

    useEffect(() => {
        FLASH_TYPES.forEach((type) => {
            if (!flash[type]) return;
            // The first line is the title, the rest goes under it.
            const [title, ...details] = flash[type].split('\n');
            toast[type](title, { description: details.join(' ') || undefined });
        });
    }, [flash]);

    return (
        <TooltipProvider delayDuration={300}>
            <SidebarProvider
                open={expanded}
                onOpenChange={setExpanded}
                style={{ '--sidebar-width': '14rem' }}
            >
                <AppSidebar user={auth.user} navigation={navigation} />

                <SidebarInset className={cn('min-w-0', surface ? 'bg-background' : 'bg-muted/40')}>
                    <div className="sticky top-0 z-30 grid h-14 shrink-0 grid-cols-[auto_minmax(0,1fr)] items-center gap-2 border-b bg-background px-3 md:grid-cols-[1fr_minmax(0,40rem)_1fr] md:px-6">
                        <div>
                            <SidebarTrigger className="md:hidden" />
                        </div>
                        {/* Search and notifications sit together in the middle. */}
                        <div className="flex min-w-0 items-center gap-1.5">
                            <GlobalSearch />
                            <NotificationsBell unread={unreadNotifications} />
                        </div>
                    </div>

                    <header ref={headerRef} className="sticky top-14 z-20 border-b bg-background">
                        <div className="mx-auto w-full max-w-[1600px] space-y-2 px-4 py-3 md:px-6">
                            {/* Buttons on top: Back on the left, the page's actions on the right.
                                Top-level pages have no Back, so their actions sit on the title row. */}
                            {back && (
                                <div className="flex min-h-9 flex-wrap items-center gap-2">
                                    {back && (
                                        <Button
                                            variant="ghost"
                                            size="sm"
                                            onClick={() => goBack(back.fallback)}
                                            className="-ml-2 text-muted-foreground"
                                        >
                                            <ArrowLeftIcon data-icon="inline-start" aria-hidden="true" />
                                            Back
                                        </Button>
                                    )}
                                    {actions && <div className="ml-auto flex shrink-0 items-center gap-2">{actions}</div>}
                                </div>
                            )}
                            {/* The title below. */}
                            <div className="flex min-h-9 min-w-0 items-center gap-3">
                                <h1 className="min-w-0 truncate font-heading text-xl font-semibold tracking-tight">
                                    {title}
                                </h1>
                                {description && <div className="flex items-center gap-2">{description}</div>}
                                {!back && actions && (
                                    <div className="ml-auto flex shrink-0 items-center gap-2">{actions}</div>
                                )}
                            </div>
                        </div>
                    </header>

                    <div className={cn('mx-auto w-full max-w-[1600px] flex-1 px-4 pt-5 pb-10 md:px-6', className)}>
                        {children}
                    </div>
                </SidebarInset>

                {/* Just below the page header, so a toast never covers its buttons. */}
                <Toaster
                    position="top-right"
                    offset={{ top: 'calc(var(--header-offset, 3.5rem) + 12px)' }}
                    mobileOffset={{ top: 'calc(var(--header-offset, 3.5rem) + 12px)' }}
                    duration={5000}
                    visibleToasts={4}
                    closeButton
                    expand
                />
            </SidebarProvider>
        </TooltipProvider>
    );
}
