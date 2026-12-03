import GoogleIcon from '@/Components/GoogleIcon';
import { Alert, AlertDescription } from '@/Components/ui/alert';
import { Button } from '@/Components/ui/button';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Separator } from '@/Components/ui/separator';
import { cn } from '@/lib/utils';
import { Head, Link, useForm } from '@inertiajs/react';
import { EyeIcon, EyeOffIcon, Loader2Icon } from 'lucide-react';
import { useState } from 'react';

// 1px gray border, no outline or ring: a focused field only turns its border
// DOST blue, and a field with an error keeps just its red border.
const INPUT =
    'h-11 rounded-[10px] border-login-input bg-background px-3.5 text-base md:text-sm ' +
    'placeholder:text-login-muted/70 focus-visible:border-brand focus-visible:ring-0 aria-invalid:ring-0';

/**
 * Two halves on desktop: the DOST blue brand panel and the form on white.
 * On phones the panel becomes a short band above the form. Real accounts use
 * Sign in with Google; the email and password form is only for demo accounts.
 */
export default function Login({ status, demoLogin }) {
    const { data, setData, post, processing, errors, reset } = useForm({
        email: '',
        password: '',
    });
    const [showPassword, setShowPassword] = useState(false);

    const submit = (e) => {
        e.preventDefault();

        post(route('login'), {
            onFinish: () => reset('password'),
        });
    };

    // The backend's messages, shown together above the Google button.
    const messages = [...new Set([errors.google, errors.email, errors.password].filter(Boolean))];

    return (
        <div className="flex min-h-svh flex-col bg-background lg:grid lg:grid-cols-2">
            <Head title="Log in" />

            <aside className="relative isolate overflow-hidden bg-linear-to-br from-brand via-brand to-brand-deep px-6 py-5 text-white lg:flex lg:flex-col lg:p-14 xl:p-20">
                {/* Decoration: a soft light glow at the top, and thin concentric rings in the
                    bottom-right corner echoing the logo's radiating circles. */}
                <div aria-hidden="true" className="pointer-events-none absolute inset-0 -z-10 hidden lg:block">
                    <div className="absolute inset-0 bg-[radial-gradient(circle_at_15%_0%,color-mix(in_oklch,white_16%,transparent),transparent_55%)]" />
                    <svg
                        viewBox="0 0 600 600"
                        fill="none"
                        className="absolute -right-45 -bottom-45 size-140 xl:size-160"
                    >
                        {[70, 120, 170, 220, 270].map((r) => (
                            <circle key={r} cx="300" cy="300" r={r} stroke="currentColor" strokeWidth="1.5" className="text-white/10" />
                        ))}
                        <circle cx="300" cy="300" r="195" stroke="currentColor" strokeWidth="3" className="text-brand-cyan/40" />
                        <circle cx="300" cy="300" r="22" fill="currentColor" className="text-brand-cyan/30" />
                    </svg>
                </div>

                <div className="lg:my-auto">
                    <div className="flex items-center gap-3 lg:gap-5 xl:gap-6">
                        <span className="flex size-11 shrink-0 items-center justify-center rounded-xl bg-white shadow-sm lg:size-24 lg:rounded-[18px] xl:size-30 xl:rounded-[22px]">
                            <img
                                src="/images/stii-logo.svg"
                                alt="DOST-STII logo"
                                className="size-8 object-contain lg:size-18 xl:size-22"
                            />
                        </span>
                        <p className="font-heading text-2xl leading-none font-bold tracking-tight lg:text-[42px] xl:text-[52px]">
                            DocuFlow
                        </p>
                    </div>

                    <p className="mt-7 hidden max-w-125 text-lg leading-snug text-brand-tint lg:block xl:text-xl">
                        A Secure Document Tracker with <span className="whitespace-nowrap">Multi-Level</span> Review
                        System for DOST-STII
                    </p>
                </div>

                <p className="hidden text-sm leading-relaxed text-login-agency lg:block">
                    Department of Science and Technology
                    <br />
                    Science and Technology Information Institute
                </p>
            </aside>

            <main className="relative isolate flex flex-1 flex-col px-6 pt-10 pb-6 sm:px-10">
                {/* Decoration: a faint dot grid in the top-right corner and a soft cyan glow in the
                    bottom-left, both fading out before the form. */}
                <div
                    aria-hidden="true"
                    className="pointer-events-none absolute top-0 right-0 -z-10 size-90 bg-[radial-gradient(var(--login-input)_1px,transparent_1px)] bg-size-[18px_18px] mask-[radial-gradient(circle_at_top_right,black,transparent_70%)]"
                />
                <div
                    aria-hidden="true"
                    className="pointer-events-none absolute inset-0 -z-10 bg-[radial-gradient(circle_at_0%_100%,var(--brand-tint),transparent_40%)]"
                />

                <div className="flex flex-1 items-center justify-center">
                    <div className="w-full max-w-110">
                        <h1 className="font-heading text-2xl font-semibold tracking-tight sm:text-[28px]">Log in</h1>
                        <p className="mt-1.5 text-sm text-login-muted">Use your DocuFlow account to continue.</p>

                        {status && (
                            <Alert className="mt-6">
                                <AlertDescription>{status}</AlertDescription>
                            </Alert>
                        )}

                        <div className="mt-8 grid gap-5">
                            {messages.length > 0 && (
                                <div
                                    id="login-errors"
                                    role="alert"
                                    className="rounded-[10px] bg-login-error-bg px-4 py-3 text-sm text-login-error"
                                >
                                    {messages.map((message) => (
                                        <p key={message}>{message}</p>
                                    ))}
                                </div>
                            )}

                            <Button
                                asChild
                                variant="outline"
                                className="h-11 w-full gap-3 rounded-[10px] bg-white text-sm font-medium"
                            >
                                {/* A normal link: Google's page can't open inside an Inertia visit. */}
                                <a href={route('auth.google')}>
                                    <GoogleIcon className="size-4.5" />
                                    Sign in with Google
                                </a>
                            </Button>
                        </div>

                        {demoLogin && (
                            <section aria-labelledby="demo-login" className="mt-7">
                                <div className="flex items-center gap-3">
                                    <Separator className="flex-1" />
                                    <h2 id="demo-login" className="text-xs font-medium text-login-muted">
                                        Demo login
                                    </h2>
                                    <Separator className="flex-1" />
                                </div>
                                <p className="mt-2 text-center text-xs text-login-muted">
                                    For demo accounts only. Real accounts use Sign in with Google.
                                </p>

                                <form onSubmit={submit} className="mt-5 grid gap-5">
                                    <div className="grid gap-2">
                                        <Label htmlFor="email">Email address</Label>
                                        <Input
                                            id="email"
                                            type="email"
                                            name="email"
                                            value={data.email}
                                            placeholder="name@stii.dost.gov.ph"
                                            autoComplete="username"
                                            onChange={(e) => setData('email', e.target.value)}
                                            aria-invalid={!!errors.email}
                                            aria-describedby={errors.email ? 'login-errors' : undefined}
                                            className={INPUT}
                                        />
                                    </div>

                                    <div className="grid gap-2">
                                        <Label htmlFor="password">Password</Label>
                                        <div className="relative">
                                            <Input
                                                id="password"
                                                type={showPassword ? 'text' : 'password'}
                                                name="password"
                                                value={data.password}
                                                placeholder="Enter your password"
                                                autoComplete="current-password"
                                                onChange={(e) => setData('password', e.target.value)}
                                                aria-invalid={!!errors.password}
                                                aria-describedby={errors.password ? 'login-errors' : undefined}
                                                // Hide Edge's own reveal button: ours is the eye on the right.
                                                className={cn(INPUT, 'pr-12 [&::-ms-reveal]:hidden')}
                                            />
                                            <button
                                                type="button"
                                                onClick={() => setShowPassword((shown) => !shown)}
                                                aria-label={showPassword ? 'Hide password' : 'Show password'}
                                                aria-pressed={showPassword}
                                                className="absolute top-1/2 right-2 flex size-9 -translate-y-1/2 items-center justify-center rounded-md text-login-muted transition-colors hover:bg-muted hover:text-foreground focus-visible:ring-3 focus-visible:ring-ring/50 focus-visible:outline-none"
                                            >
                                                {showPassword ? (
                                                    <EyeOffIcon aria-hidden="true" className="size-4.5" />
                                                ) : (
                                                    <EyeIcon aria-hidden="true" className="size-4.5" />
                                                )}
                                            </button>
                                        </div>
                                    </div>

                                    <Button
                                        type="submit"
                                        disabled={processing}
                                        className="mt-1 h-11 w-full rounded-[10px] text-sm font-semibold"
                                    >
                                        {processing && <Loader2Icon className="animate-spin" aria-hidden="true" />}
                                        {processing ? 'Logging in…' : 'Log in'}
                                    </Button>
                                </form>
                            </section>
                        )}

                        <p className="mt-5 text-center text-xs leading-relaxed text-balance text-login-muted">
                            By logging in, you agree to how DocuFlow handles your data.
                            <br />
                            <Link
                                href={route('privacy')}
                                className="font-medium text-brand underline underline-offset-4 hover:no-underline"
                            >
                                Read the Privacy Notice
                            </Link>
                        </p>

                        <p className="mt-3 text-center text-xs text-login-muted">
                            Can&apos;t log in? Contact your system administrator.
                        </p>
                    </div>
                </div>

                <footer className="pt-10 text-center text-xs text-login-muted">© {new Date().getFullYear()} DOST-STII</footer>
            </main>
        </div>
    );
}
