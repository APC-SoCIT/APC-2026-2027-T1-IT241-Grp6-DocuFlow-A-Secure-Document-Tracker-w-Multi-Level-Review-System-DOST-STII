import { Card, CardContent } from '@/Components/ui/card';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head } from '@inertiajs/react';

// The Super Admin's home screen. The document list comes later.
export default function All() {
    return (
        <AuthenticatedLayout title="All Documents">
            <Head title="All Documents" />

            <Card>
                <CardContent className="flex h-40 items-center justify-center text-[13px] text-muted-foreground">
                    No documents to show yet.
                </CardContent>
            </Card>
        </AuthenticatedLayout>
    );
}
