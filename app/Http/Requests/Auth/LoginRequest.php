<?php

namespace App\Http\Requests\Auth;

use App\Http\Middleware\EnsureAccountIsActive;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\AuditService;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class LoginRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string'],
        ];
    }

    /**
     * Attempt to authenticate the request's credentials.
     *
     * @throws ValidationException
     */
    public function authenticate(): void
    {
        $this->ensureIsNotRateLimited();

        if (! Auth::validate(['email' => $this->accountEmail(), 'password' => $this->string('password')->value()])) {
            RateLimiter::hit($this->throttleKey());

            throw ValidationException::withMessages([
                'email' => trans('auth.failed'),
            ]);
        }

        // Only checked after the password matches, so a wrong password never
        // reveals whether an account is disabled.
        /** @var User $user */
        $user = Auth::getLastAttempted();
        if (! $user->isActive()) {
            app(AuditService::class)->record(AuditLog::LOGIN_BLOCKED, $user, target: $user, details: 'The account is disabled.');

            throw ValidationException::withMessages([
                'email' => $user->isSuperAdmin()
                    ? EnsureAccountIsActive::SUPER_ADMIN_DISABLED
                    : EnsureAccountIsActive::DISABLED,
            ]);
        }

        // Never "remember me": the session must always time out.
        Auth::login($user, false);

        RateLimiter::clear($this->throttleKey());
    }

    /**
     * The email address to log in with. A seeded account that was given a
     * real address can still be reached by its demo address.
     */
    private function accountEmail(): string
    {
        $email = $this->string('email')->value();
        if (User::where('email', $email)->exists()) {
            return $email;
        }

        return match (strtolower($email)) {
            'source@docuflow.test' => config('docuflow.source_email'),
            'l1@docuflow.test' => config('docuflow.l1_email'),
            'l2@docuflow.test' => config('docuflow.l2_email'),
            'l3@docuflow.test' => config('docuflow.l3_email'),
            'superadmin@docuflow.test' => config('docuflow.super_admin_email'),
            'backupadmin@docuflow.test' => config('docuflow.backup_admin_email'),
            default => $email,
        };
    }

    /**
     * Ensure the login request is not rate limited.
     *
     * @throws ValidationException
     */
    public function ensureIsNotRateLimited(): void
    {
        if (! RateLimiter::tooManyAttempts($this->throttleKey(), 5)) {
            return;
        }

        event(new Lockout($this));

        $seconds = RateLimiter::availableIn($this->throttleKey());

        throw ValidationException::withMessages([
            'email' => trans('auth.throttle', [
                'seconds' => $seconds,
                'minutes' => ceil($seconds / 60),
            ]),
        ]);
    }

    /**
     * Get the rate limiting throttle key for the request.
     */
    public function throttleKey(): string
    {
        return Str::transliterate(Str::lower($this->string('email')).'|'.$this->ip());
    }
}
