import { Button } from '@/Components/ui/button';
import { Head, Link, usePage } from '@inertiajs/react';
import { ArrowLeftIcon, ClockIcon, DatabaseIcon, EyeIcon, MailIcon, ShieldCheckIcon, TargetIcon } from 'lucide-react';

// TODO: confirm with DOST-STII: the Data Protection Officer's contact
// details and how long records are kept. These are placeholders.
const DATA_PROTECTION_OFFICER = {
    name: 'DOST-STII Data Protection Officer',
    email: 'dpo@stii.dost.gov.ph',
    address: 'DOST-STII, DOST Compound, General Santos Avenue, Bicutan, Taguig City',
};
const RETENTION =
    'DocuFlow keeps documents, remarks and their history for as long as DOST-STII’s records retention rules require, then removes them. Your account details are kept while you have a DocuFlow account.';

// One section: an icon in a light cyan circle, the heading, then the text.
function Section({ icon: Icon, title, children }) {
    return (
        <section className="flex gap-4 border-t border-border/70 py-6 first:border-t-0 first:pt-0 last:pb-0">
            <span className="flex size-9 shrink-0 items-center justify-center rounded-full bg-brand-tint text-brand">
                <Icon aria-hidden="true" className="size-4.5" />
            </span>
            <div className="min-w-0 flex-1 space-y-2">
                <h2 className="font-heading text-base font-semibold">{title}</h2>
                <div className="space-y-2 text-sm leading-relaxed text-foreground/85">{children}</div>
            </div>
        </section>
    );
}

function List({ children }) {
    return <ul className="list-disc space-y-1.5 pl-5 marker:text-brand">{children}</ul>;
}

/**
 * Privacy Notice: open to everyone, linked from the login page. Same look as
 * the login page: a DOST blue band with the title, the notice on a white card.
 */
export default function Privacy() {
    const { auth } = usePage().props;
    const back = auth.user
        ? { href: route('dashboard'), label: 'Back to DocuFlow' }
        : { href: route('login'), label: 'Back to log in' };

    return (
        <div className="flex min-h-svh flex-col bg-muted/40">
            <Head title="Privacy Notice" />

            <header className="relative isolate overflow-hidden bg-linear-to-br from-brand via-brand to-brand-deep text-white">
                {/* Decoration, as on the login page: a soft glow and thin rings. */}
                <div aria-hidden="true" className="pointer-events-none absolute inset-0 -z-10">
                    <div className="absolute inset-0 bg-[radial-gradient(circle_at_15%_0%,color-mix(in_oklch,white_16%,transparent),transparent_55%)]" />
                    <svg viewBox="0 0 600 600" fill="none" className="absolute -top-60 -right-40 size-140">
                        {[70, 120, 170, 220, 270].map((r) => (
                            <circle key={r} cx="300" cy="300" r={r} stroke="currentColor" strokeWidth="1.5" className="text-white/10" />
                        ))}
                        <circle cx="300" cy="300" r="195" stroke="currentColor" strokeWidth="3" className="text-brand-cyan/40" />
                    </svg>
                </div>

                <div className="mx-auto w-full max-w-3xl px-4 pt-6 pb-24 sm:px-6">
                    <div className="flex items-center justify-between gap-4">
                        <div className="flex items-center gap-2.5">
                            <span className="flex size-9 shrink-0 items-center justify-center rounded-lg bg-white shadow-sm">
                                <img src="/images/stii-logo.svg" alt="DOST-STII logo" className="size-6.5 object-contain" />
                            </span>
                            <span className="font-heading text-lg font-bold tracking-tight">DocuFlow</span>
                        </div>
                        <Link
                            href={back.href}
                            className="inline-flex items-center gap-1.5 rounded-md px-2 py-1 text-sm font-medium text-white/90 transition-colors hover:bg-white/10 hover:text-white focus-visible:ring-3 focus-visible:ring-white/40 focus-visible:outline-none"
                        >
                            <ArrowLeftIcon aria-hidden="true" className="size-4" />
                            {back.label}
                        </Link>
                    </div>

                    <h1 className="mt-10 font-heading text-[28px] font-semibold tracking-tight sm:text-3xl">Privacy Notice</h1>
                    <p className="mt-2 text-brand-tint">How DocuFlow uses your personal information.</p>
                </div>
            </header>

            {/* Positioned, so the card overlaps the band instead of sliding under it. */}
            <main className="relative mx-auto -mt-14 w-full max-w-3xl flex-1 px-4 pb-10 sm:px-6">
                <article className="rounded-2xl bg-card p-6 shadow-sm ring-1 ring-foreground/10 sm:p-8">
                    <Section icon={DatabaseIcon} title="What DocuFlow keeps">
                        <List>
                            <li>Your name, email address and profile photo.</li>
                            <li>The documents (Google Workspace links or uploaded files) you submit.</li>
                            <li>The remarks and change notes you write, and the review actions you take.</li>
                            <li>
                                A record of what happens in DocuFlow: logging in and out, submissions, reviews and
                                downloads, with the date and time.
                            </li>
                        </List>
                    </Section>

                    <Section icon={TargetIcon} title="Why">
                        <p>
                            To send each document to the right reviewers, track its review and turnaround time, notify
                            the people involved, and keep a record of who did what for DOST-STII.
                        </p>
                    </Section>

                    <Section icon={EyeIcon} title="Who can see it">
                        <List>
                            <li>You can see the documents you submit and the remarks about them.</li>
                            <li>
                                The reviewers a document is assigned to can see it, its remarks and its history. The
                                Division Chief (L3) can see documents that reached Level 3.
                            </li>
                            <li>The Super Admin, who runs DocuFlow for DOST-STII, can see every document.</li>
                        </List>
                    </Section>

                    <Section icon={ClockIcon} title="How long it is kept">
                        <p>{RETENTION}</p>
                    </Section>

                    <Section icon={ShieldCheckIcon} title="Your rights and how to reach us">
                        <p>
                            Under the Data Privacy Act of 2012 (Republic Act No. 10173), you can ask to see, correct or
                            object to the use of your personal information. Contact:
                        </p>
                        <div className="flex gap-3 rounded-xl bg-brand-tint/60 px-4 py-3.5">
                            <MailIcon aria-hidden="true" className="mt-0.5 size-4 shrink-0 text-brand" />
                            <p>
                                <span className="block font-medium text-foreground">{DATA_PROTECTION_OFFICER.name}</span>
                                <a
                                    href={`mailto:${DATA_PROTECTION_OFFICER.email}`}
                                    className="font-medium text-brand underline underline-offset-4 hover:no-underline"
                                >
                                    {DATA_PROTECTION_OFFICER.email}
                                </a>
                                <span className="block text-muted-foreground">{DATA_PROTECTION_OFFICER.address}</span>
                            </p>
                        </div>
                    </Section>
                </article>

                <div className="mt-6 flex justify-center">
                    <Button asChild>
                        <Link href={back.href}>{back.label}</Link>
                    </Button>
                </div>
            </main>

            <footer className="pb-6 text-center text-xs text-login-muted">© {new Date().getFullYear()} DOST-STII</footer>
        </div>
    );
}
