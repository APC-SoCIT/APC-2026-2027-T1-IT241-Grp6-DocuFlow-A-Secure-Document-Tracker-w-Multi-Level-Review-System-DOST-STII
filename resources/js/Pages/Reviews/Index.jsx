import DocumentTable from '@/Components/DocumentTable';
import SummaryCards from '@/Components/SummaryCards';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { ROLE_LABELS } from '@/lib/status';
import { Head } from '@inertiajs/react';

// For the Division Chief: how many reviews each L1 and L2 has waiting.
function Workload({ reviewers }) {
    return (
        // Like the summary groups: a small label, then rows with faint lines, no box.
        <section aria-label="Workload" className="space-y-2">
            <h2 className="text-xs font-medium text-muted-foreground">Workload</h2>
            <div>
                <table className="w-full text-[13px]">
                    <thead className="sr-only">
                        <tr>
                            <th>Reviewer</th>
                            <th>Role</th>
                            <th>Pending reviews</th>
                        </tr>
                    </thead>
                    <tbody>
                        {reviewers.map((reviewer) => (
                            <tr key={reviewer.id} className="border-t border-line-row first:border-t-0">
                                <td className="py-2 pl-4 font-medium">{reviewer.name}</td>
                                <td className="py-2 text-muted-foreground">{ROLE_LABELS[reviewer.role]}</td>
                                <td className="py-2 pr-4 text-right tabular-nums">
                                    {reviewer.pending} <span className="text-muted-foreground">pending</span>
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
        </section>
    );
}

export default function Index({ summary, workload, documents }) {
    return (
        <AuthenticatedLayout title="Review queue">
            <Head title="Review queue" />

            <div className="space-y-6">
                <SummaryCards groups={summary} />

                <DocumentTable documents={documents} showReviewState emptyMessage="No documents waiting for review." />

                {workload && <Workload reviewers={workload} />}
            </div>
        </AuthenticatedLayout>
    );
}
