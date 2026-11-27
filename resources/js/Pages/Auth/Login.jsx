import { Alert, AlertDescription } from '@/Components/ui/alert';
import { Button } from '@/Components/ui/button';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { cn } from '@/lib/utils';
import { Head, Link, useForm } from '@inertiajs/react';
import { EyeIcon, EyeOffIcon, Loader2Icon } from 'lucide-react';
import { useState } from 'react';

// 52px tall, 1px gray border; on focus a 2px cyan border (the second pixel
// drawn inside, so the field doesn't shift) with a soft 4px tint ring.
const INPUT =
    'h-[52px] rounded-[10px] border-login-input bg-background px-4 text-base md:text-[15px] ' +
    'placeholder:text-login-muted/70 focus-visible:border-brand-cyan focus-visible:ring-4 ' +
    'focus-visible:ring-brand-tint focus-visible:shadow-[inset_0_0_0_1px_var(--brand-cyan)]';

/**
 * Two halves on desktop: the DOST blue brand panel and the form on white.
 * On phones the panel becomes a short band above the form.
 */
export default function Login({ status }) {
    const { data, setData, post, processing, errors, reset } = useForm({
        email: '',
        password: '',
        // No "Remember me" box: always false, as when it was left unticked.
        remember: false,
    });
    const [showPassword, setShowPassword] = useState(false);

    const submit = (e) => {
        e.preventDefault();

        post(route('login'), {
            onFinish: () => reset('password'),
        });
    };

    // The backend's messages, shown together above the Email field.
    const messages = [...new Set([errors.email, errors.password].filter(Boolean))];

    return (
        <div className="flex min-h-svh flex-col bg-background lg:grid lg:grid-cols-2">
            <Head title="Log in" />

            <aside className="relative isolate overflow-hidden bg-linear-to-b from-brand to-brand-deep px-6 py-5 text-white lg:flex lg:flex-col lg:p-14 xl:p-20">
                {/* Decoration: soft quarter circles echoing the logo's shapes. */}
                <div aria-hidden="true" className="pointer-events-none absolute inset-0 -z-10 hidden lg:block">
                    <span className="absolute right-0 bottom-0 size-[340px] rounded-tl-full bg-white/[0.06] xl:size-[400px]" />
                    <span className="absolute right-0 bottom-[340px] size-[170px] rounded-bl-full bg-brand-cyan/15 xl:bottom-[400px] xl:size-[200px]" />
                    <span className="absolute right-[340px] bottom-0 size-[110px] rounded-tr-full bg-brand-cyan/10 xl:right-[400px] xl:size-[130px]" />
                </div>

                <div className="lg:my-auto">
                    <div className="flex items-center gap-3 lg:gap-6 xl:gap-7">
                        <span className="flex size-11 shrink-0 items-center justify-center rounded-xl bg-white shadow-sm lg:size-28 lg:rounded-[20px] xl:size-[150px] xl:rounded-[24px]">
                            <img
                                src="/images/stii-logo.svg"
                                alt="DOST-STII logo"
                                className="size-8 object-contain lg:size-20 xl:size-28"
                            />
                        </span>
                        <p className="font-heading text-2xl leading-none font-bold tracking-tight lg:text-[52px] xl:text-[68px]">
                            DocuFlow
                        </p>
                    </div>

                    <p className="mt-9 hidden max-w-[560px] text-xl leading-snug text-brand-tint lg:block xl:text-[26px]">
                        A Secure Document Tracker with <span className="whitespace-nowrap">Multi-Level</span> Review
                        System for DOST-STII
                    </p>
                </div>

                <p className="hidden text-base leading-relaxed text-login-agency lg:block">
                    Department of Science and Technology
                    <br />
                    Science and Technology Information Institute
                </p>
            </aside>

            <main className="relative isolate flex flex-1 flex-col px-6 pt-10 pb-6 sm:px-10">
                {/* Decoration: a faint dot grid in the top-right corner, fading out before the form. */}
                <div
                    aria-hidden="true"
                    className="pointer-events-none absolute top-0 right-0 -z-10 size-[360px] bg-[radial-gradient(var(--login-input)_1px,transparent_1px)] bg-size-[18px_18px] [mask-image:radial-gradient(circle_at_top_right,black,transparent_70%)]"
                />

                <div className="flex flex-1 items-center justify-center">
                    <div className="w-full max-w-[520px]">
                        <h1 className="font-heading text-[28px] font-semibold tracking-tight sm:text-4xl">Log in</h1>
                        <p className="mt-2 text-login-muted">Use your DocuFlow account to continue.</p>

                        {status && (
                            <Alert className="mt-6">
                                <AlertDescription>{status}</AlertDescription>
                            </Alert>
                        )}

                        <form onSubmit={submit} className="mt-8 grid gap-5">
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

                            <div className="grid gap-2">
                                <Label htmlFor="email">Email address</Label>
                                <Input
                                    id="email"
                                    type="email"
                                    name="email"
                                    value={data.email}
                                    placeholder="name@stii.dost.gov.ph"
                                    autoComplete="username"
                                    autoFocus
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
                                        className={cn(INPUT, 'pr-12')}
                                    />
                                    <button
                                        type="button"
                                        onClick={() => setShowPassword((shown) => !shown)}
                                        aria-label={showPassword ? 'Hide password' : 'Show password'}
                                        aria-pressed={showPassword}
                                        className="absolute top-1/2 right-2 flex size-9 -translate-y-1/2 items-center justify-center rounded-md text-login-muted transition-colors hover:bg-muted hover:text-foreground focus-visible:ring-3 focus-visible:ring-ring/50 focus-visible:outline-none"
                                    >
                                        {showPassword ? (
                                            <EyeOffIcon aria-hidden="true" className="size-[18px]" />
                                        ) : (
                                            <EyeIcon aria-hidden="true" className="size-[18px]" />
                                        )}
                                    </button>
                                </div>
                            </div>

                            <Button
                                type="submit"
                                disabled={processing}
                                className="mt-1 h-[54px] w-full rounded-[10px] text-base font-semibold"
                            >
                                {processing && <Loader2Icon className="animate-spin" aria-hidden="true" />}
                                {processing ? 'Logging in…' : 'Log in'}
                            </Button>
                        </form>

                        <p className="mt-6 text-center text-[13px] leading-relaxed text-balance text-login-muted">
                            By logging in, you agree to how DocuFlow handles your data.
                            <br />
                            <Link
                                href={route('privacy')}
                                className="font-medium text-brand underline underline-offset-4 hover:no-underline"
                            >
                                Read the Privacy Notice
                            </Link>
                        </p>

                        <p className="mt-4 text-center text-[13px] text-login-muted">
                            Can&apos;t log in? Contact your system administrator.
                        </p>
                    </div>
                </div>

                <footer className="pt-10 text-center text-xs text-login-muted">© {new Date().getFullYear()} DOST-STII</footer>
            </main>
        </div>
    );
}
