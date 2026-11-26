import { cn } from '@/lib/utils';

// `wide` for reading pages (the privacy notice) rather than a small form.
export default function GuestLayout({ children, wide = false }) {
    return (
        <div className="flex min-h-svh flex-col items-center justify-center gap-6 bg-muted px-4 py-12">
            <span className="font-heading text-xl font-semibold">DocuFlow</span>

            <div className={cn('w-full', wide ? 'max-w-2xl' : 'max-w-sm')}>{children}</div>
        </div>
    );
}
