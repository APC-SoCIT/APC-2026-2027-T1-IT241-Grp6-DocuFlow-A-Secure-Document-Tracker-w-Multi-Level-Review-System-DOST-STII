import { Button } from '@/Components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/Components/ui/card';
import GuestLayout from '@/Layouts/GuestLayout';
import { Head, Link, usePage } from '@inertiajs/react';

// TODO: confirm with DOST-STII: the Data Protection Officer's contact
// details and how long records are kept. These are placeholders.
const DATA_PROTECTION_OFFICER = {
    name: 'DOST-STII Data Protection Officer',
    email: 'dpo@stii.dost.gov.ph',
    address: 'DOST-STII, DOST Compound, General Santos Avenue, Bicutan, Taguig City',
};
const RETENTION =
    'DocuFlow keeps documents, remarks and their history for as long as DOST-STII’s records retention rules require, then removes them. Your account details are kept while you have a DocuFlow account.';

function Section({ title, children }) {
    return (
        <section className="space-y-2">
            <h2 className="text-sm font-semibold">{title}</h2>
            <div className="space-y-2 text-sm leading-relaxed text-foreground/90">{children}</div>
        </section>
    );
}

/**
 * Privacy Notice: open to everyone, linked from the login page.
 */
export default function Privacy() {
    const { auth } = usePage().props;

    return (
        <GuestLayout wide>
            <Head title="Privacy Notice" />

            <Card>
                <CardHeader>
                    <CardTitle className="text-lg">Privacy Notice</CardTitle>
                    <CardDescription>How DocuFlow uses your personal information.</CardDescription>
                </CardHeader>
                <CardContent className="space-y-6">
                    <Section title="What DocuFlow keeps">
                        <ul className="list-disc space-y-1 pl-5">
                            <li>Your name, email address and profile photo.</li>
                            <li>The documents (Google Workspace links or uploaded files) you submit.</li>
                            <li>The remarks and change notes you write, and the review actions you take.</li>
                            <li>
                                A record of what happens in DocuFlow: logging in and out, submissions, reviews and
                                downloads, with the date and time.
                            </li>
                        </ul>
                    </Section>

                    <Section title="Why">
                        <p>
                            To send each document to the right reviewers, track its review and turnaround time,
                            notify the people involved, and keep a record of who did what for DOST-STII.
                        </p>
                    </Section>

                    <Section title="Who can see it">
                        <ul className="list-disc space-y-1 pl-5">
                            <li>You can see the documents you submit and the remarks about them.</li>
                            <li>
                                The reviewers a document is assigned to can see it, its remarks and its history. The
                                Division Chief (L3) can see documents that reached Level 3.
                            </li>
                            <li>The Super Admin, who runs DocuFlow for DOST-STII, can see every document.</li>
                        </ul>
                    </Section>

                    <Section title="How long it is kept">
                        <p>{RETENTION}</p>
                    </Section>

                    <Section title="Your rights and how to reach us">
                        <p>
                            Under the Data Privacy Act of 2012 (Republic Act No. 10173), you can ask to see, correct or
                            object to the use of your personal information. Contact:
                        </p>
                        <p className="rounded-lg bg-muted/60 px-3.5 py-3">
                            <span className="block font-medium">{DATA_PROTECTION_OFFICER.name}</span>
                            <a
                                href={`mailto:${DATA_PROTECTION_OFFICER.email}`}
                                className="underline underline-offset-4 hover:no-underline"
                            >
                                {DATA_PROTECTION_OFFICER.email}
                            </a>
                            <span className="block text-muted-foreground">{DATA_PROTECTION_OFFICER.address}</span>
                        </p>
                    </Section>

                    <div className="border-t pt-4">
                        <Button variant="outline" asChild>
                            <Link href={auth.user ? route('dashboard') : route('login')}>
                                {auth.user ? 'Back to DocuFlow' : 'Back to log in'}
                            </Link>
                        </Button>
                    </div>
                </CardContent>
            </Card>
        </GuestLayout>
    );
}
