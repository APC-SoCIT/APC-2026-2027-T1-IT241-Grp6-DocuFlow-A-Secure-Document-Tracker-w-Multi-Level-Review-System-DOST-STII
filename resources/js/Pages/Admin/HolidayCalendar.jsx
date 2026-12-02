import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head } from '@inertiajs/react';

export default function Page() {
    return (
        <AuthenticatedLayout title="Holiday Calendar">
            <Head title="Holiday Calendar" />
        </AuthenticatedLayout>
    );
}
