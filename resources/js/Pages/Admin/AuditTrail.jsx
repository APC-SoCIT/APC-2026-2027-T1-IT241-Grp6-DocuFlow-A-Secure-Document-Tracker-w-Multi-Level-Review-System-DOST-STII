import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head } from '@inertiajs/react';

export default function Page() {
    return (
        <AuthenticatedLayout title="Audit Trail">
            <Head title="Audit Trail" />
        </AuthenticatedLayout>
    );
}
