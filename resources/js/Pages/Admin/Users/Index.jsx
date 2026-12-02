import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head } from '@inertiajs/react';

export default function Page() {
    return (
        <AuthenticatedLayout title="User Accounts">
            <Head title="User Accounts" />
        </AuthenticatedLayout>
    );
}
