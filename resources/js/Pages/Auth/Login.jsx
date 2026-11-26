import FieldError from '@/Components/FieldError';
import { Alert, AlertDescription } from '@/Components/ui/alert';
import { Button } from '@/Components/ui/button';
import { Checkbox } from '@/Components/ui/checkbox';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Head, Link, useForm } from '@inertiajs/react';
import { EyeIcon, EyeOffIcon, FileUpIcon, LayersIcon, Loader2Icon, LockIcon, MailIcon, TimerIcon } from 'lucide-react';
import { useState } from 'react';

const FEATURES = [
    { icon: FileUpIcon, text: 'Submit documents and attach files or links' },
    { icon: LayersIcon, text: 'Review in up to 3 levels' },
    { icon: TimerIcon, text: 'Track turnaround time in working days' },
];

/**
 * Split layout: a DOST blue brand panel (a short band on phones) and the
 * form on white. The logo sits on a white tile so it keeps its own colors.
 */
export default function Login({ status }) {
    const { data, setData, post, processing, errors, reset } = useForm({
        email: '',
        password: '',
        remember: false,
    });
    const [showPassword, setShowPassword] = useState(false);

    const submit = (e) => {
        e.preventDefault();

        post(route('login'), {
            onFinish: () => reset('password'),
        });
    };

    return (
        <div className="grid min-h-svh bg-background lg:grid-cols-2">
            <Head title="Log in" />

            <aside className="flex flex-col gap-8 bg-brand px-6 py-8 text-white sm:px-10 lg:px-14 lg:py-14">
                {/* Agency lockup: the logo with the agency name beside it. */}
                <div className="flex items-center gap-3">
                    <span className="flex size-12 shrink-0 items-center justify-center rounded-xl bg-white shadow-sm lg:size-14">
                        <img src="/images/stii-logo.svg" alt="DOST-STII logo" className="size-9 object-contain lg:size-10" />
                    </span>
                    <div className="min-w-0 leading-tight">
                        <p className="font-heading text-base font-semibold tracking-wide">DOST-STII</p>
                        <p className="text-xs text-white lg:text-[13px]">
                            Department of Science and Technology –{' '}
                            <span className="whitespace-nowrap">Science and Technology Information Institute</span>
                        </p>
                    </div>
                </div>

                <div className="space-y-6 lg:my-auto">
                    <div className="space-y-3">
                        <p className="font-heading text-3xl font-semibold tracking-tight lg:text-4xl">DocuFlow</p>
                        <span aria-hidden="true" className="block h-1 w-12 rounded-full bg-brand-cyan" />
                        <p className="max-w-sm text-base text-white/90 lg:text-lg">Document tracking and multi-level review</p>
                    </div>

                    {/* What the system does, at a glance (desktop only, to keep the phone band short). */}
                    <ul className="hidden max-w-sm gap-3.5 text-[15px] lg:grid">
                        {FEATURES.map(({ icon: Icon, text }) => (
                            <li key={text} className="flex items-center gap-3">
                                <span className="flex size-8 shrink-0 items-center justify-center rounded-full bg-brand-cyan">
                                    <Icon aria-hidden="true" className="size-4 text-white" />
                                </span>
                                {text}
                            </li>
                        ))}
                    </ul>
                </div>
            </aside>

            <main className="flex flex-col items-center justify-center px-6 py-10 sm:px-10">
                <div className="w-full max-w-sm space-y-8">
                    <div className="space-y-1.5">
                        <h1 className="font-heading text-2xl font-semibold tracking-tight">Log in</h1>
                        <p className="text-sm text-muted-foreground">Use your DocuFlow account to continue.</p>
                    </div>

                    {status && (
                        <Alert>
                            <AlertDescription>{status}</AlertDescription>
                        </Alert>
                    )}

                    <form onSubmit={submit} className="grid gap-5">
                        <div className="grid gap-2">
                            <Label htmlFor="email">Email</Label>
                            <div className="relative">
                                <MailIcon
                                    aria-hidden="true"
                                    className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
                                />
                                <Input
                                    id="email"
                                    type="email"
                                    name="email"
                                    value={data.email}
                                    autoComplete="username"
                                    autoFocus
                                    onChange={(e) => setData('email', e.target.value)}
                                    aria-invalid={!!errors.email}
                                    className="h-10 pl-9"
                                />
                            </div>
                            <FieldError message={errors.email} />
                        </div>

                        <div className="grid gap-2">
                            <Label htmlFor="password">Password</Label>
                            <div className="relative">
                                <LockIcon
                                    aria-hidden="true"
                                    className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
                                />
                                <Input
                                    id="password"
                                    type={showPassword ? 'text' : 'password'}
                                    name="password"
                                    value={data.password}
                                    autoComplete="current-password"
                                    onChange={(e) => setData('password', e.target.value)}
                                    aria-invalid={!!errors.password}
                                    className="h-10 pr-10 pl-9"
                                />
                                <button
                                    type="button"
                                    onClick={() => setShowPassword((shown) => !shown)}
                                    aria-label={showPassword ? 'Hide password' : 'Show password'}
                                    aria-pressed={showPassword}
                                    className="absolute top-1/2 right-1.5 flex size-7 -translate-y-1/2 items-center justify-center rounded-md text-muted-foreground transition-colors hover:bg-muted hover:text-foreground focus-visible:ring-3 focus-visible:ring-ring/50 focus-visible:outline-none"
                                >
                                    {showPassword ? (
                                        <EyeOffIcon aria-hidden="true" className="size-4" />
                                    ) : (
                                        <EyeIcon aria-hidden="true" className="size-4" />
                                    )}
                                </button>
                            </div>
                            <FieldError message={errors.password} />
                        </div>

                        <div className="flex items-center gap-2">
                            <Checkbox
                                id="remember"
                                name="remember"
                                checked={data.remember}
                                onCheckedChange={(checked) => setData('remember', checked === true)}
                            />
                            <Label htmlFor="remember" className="font-normal">
                                Remember me
                            </Label>
                        </div>

                        <Button type="submit" size="lg" className="h-10 w-full" disabled={processing}>
                            {processing && <Loader2Icon className="animate-spin" aria-hidden="true" />}
                            {processing ? 'Logging in…' : 'Log in'}
                        </Button>
                    </form>

                    <p className="text-center text-xs text-muted-foreground">
                        <Link
                            href={route('privacy')}
                            className="font-medium text-foreground underline underline-offset-4 hover:no-underline"
                        >
                            Privacy Notice
                        </Link>
                        <span aria-hidden="true"> · </span>© {new Date().getFullYear()} DOST-STII
                    </p>
                </div>
            </main>
        </div>
    );
}
