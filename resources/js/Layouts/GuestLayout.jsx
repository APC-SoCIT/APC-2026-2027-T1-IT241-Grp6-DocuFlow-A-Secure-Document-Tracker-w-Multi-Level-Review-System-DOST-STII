import { cn } from '@/lib/utils';

// `wide` for reading pages (the privacy notice) rather than a small form.
// `logo` shows the DOST-STII logo above the DocuFlow name (the login page).
export default function GuestLayout({ children, wide = false, logo = false }) {
    return (
        <div className="flex min-h-svh flex-col items-center justify-center gap-6 bg-muted px-4 py-12">
            <div className="flex flex-col items-center gap-3">
                {logo && <img src="/images/stii-logo.svg" alt="DOST-STII logo" className="size-16 object-contain" />}
                <span className="font-heading text-xl font-semibold">DocuFlow</span>
            </div>

            <div className={cn('w-full', wide ? 'max-w-2xl' : 'max-w-sm')}>{children}</div>
        </div>
    );
}
