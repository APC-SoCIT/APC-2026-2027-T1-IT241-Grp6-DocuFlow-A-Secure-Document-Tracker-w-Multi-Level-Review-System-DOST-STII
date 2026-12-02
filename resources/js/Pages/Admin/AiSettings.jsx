import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head } from '@inertiajs/react';

export default function Page() {
    return (
        <AuthenticatedLayout title="AI Settings">
            <Head title="AI Settings" />
        </AuthenticatedLayout>
    );
}
