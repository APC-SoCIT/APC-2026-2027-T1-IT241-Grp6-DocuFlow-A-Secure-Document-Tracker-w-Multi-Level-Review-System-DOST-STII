import { Avatar, AvatarFallback, AvatarImage } from '@/Components/ui/avatar';
import { Badge } from '@/Components/ui/badge';
import { Card, CardContent } from '@/Components/ui/card';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { cn } from '@/lib/utils';
import { Head } from '@inertiajs/react';

function initials(name) {
    return name
        .split(/\s+/)
        .filter(Boolean)
        .slice(0, 2)
        .map((part) => part[0].toUpperCase())
        .join('');
}

function Field({ label, children }) {
    return (
        <div>
            <dt className="text-xs text-muted-foreground">{label}</dt>
            <dd className="mt-0.5 text-sm font-medium">{children}</dd>
        </div>
    );
}

/**
 * View Profile: read-only. Shows the Google photo, or the initials without one.
 */
export default function Show({ profile }) {
    const active = profile.status === 'Active';

    return (
        <AuthenticatedLayout title="Profile" back={{ fallback: route('dashboard') }}>
            <Head title="Profile" />

            <Card className="max-w-2xl">
                <CardContent className="space-y-6">
                    <div className="flex items-center gap-4">
                        <Avatar className="size-16 rounded-xl">
                            {profile.profile_photo_url && (
                                <AvatarImage
                                    src={profile.profile_photo_url}
                                    alt=""
                                    className="rounded-xl"
                                    referrerPolicy="no-referrer"
                                />
                            )}
                            <AvatarFallback className="rounded-xl bg-muted text-lg font-semibold">
                                {initials(profile.name)}
                            </AvatarFallback>
                        </Avatar>
                        <div className="min-w-0">
                            <p className="truncate text-lg font-semibold">{profile.name}</p>
                            <p className="truncate text-sm text-muted-foreground">{profile.email}</p>
                        </div>
                    </div>

                    <dl className="grid gap-4 sm:grid-cols-2">
                        <Field label="Full name">{profile.name}</Field>
                        <Field label="Email address">{profile.email}</Field>
                        <Field label="Role">{profile.role_label}</Field>
                        <Field label="Account status">
                            <Badge
                                className={cn(
                                    active
                                        ? 'bg-status-approved-bg text-status-approved'
                                        : 'bg-status-returned-bg text-status-returned',
                                )}
                            >
                                {profile.status}
                            </Badge>
                        </Field>
                    </dl>

                    <p className="rounded-lg bg-muted/60 px-3.5 py-3 text-[13px] text-muted-foreground">
                        Only the Super Admin can change your email address, role, or account status. To change
                        your name or photo, update your Google account. DocuFlow shows the change on your next login.
                    </p>
                </CardContent>
            </Card>
        </AuthenticatedLayout>
    );
}
