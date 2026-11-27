import FieldError from '@/Components/FieldError';
import { Alert, AlertDescription } from '@/Components/ui/alert';
import { Button } from '@/Components/ui/button';
import { Checkbox } from '@/Components/ui/checkbox';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Head, Link, useForm } from '@inertiajs/react';
import { EyeIcon, EyeOffIcon, Loader2Icon, LockIcon, MailIcon } from 'lucide-react';
import { useState } from 'react';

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

            <aside className="flex flex-col gap-6 bg-brand px-6 py-8 text-white sm:px-10 lg:justify-between lg:px-14 lg:py-14">
                <span className="flex size-14 items-center justify-center rounded-2xl bg-white shadow-sm lg:size-16">
                    <img src="/images/stii-logo.svg" alt="DOST-STII logo" className="size-10 object-contain lg:size-12" />
                </span>

                <div className="space-y-2">
                    <p className="font-heading text-3xl font-semibold tracking-tight lg:text-4xl">DocuFlow</p>
                    <p className="max-w-sm text-base text-white/90 lg:text-lg">Document tracking and multi-level review</p>
                </div>

                <p className="max-w-sm text-sm leading-relaxed text-white">
                    Department of Science and Technology – Science and Technology Information Institute
                </p>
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
