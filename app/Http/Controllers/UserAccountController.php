<?php

namespace App\Http\Controllers;

use App\Models\Role;
use App\Models\User;
use App\Services\DivisionChiefService;
use App\Services\UserAccountService;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * UC-03.2: User Accounts (Super Admin).
 */
class UserAccountController extends Controller
{
    public function __construct(
        private UserAccountService $accounts,
        private DivisionChiefService $divisionChief,
    ) {}

    /**
     * Every account, with how many are active per role and how many are
     * disabled. Search by name or email; filter by role and status.
     */
    public function index(Request $request): Response
    {
        $filters = array_filter($request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'role' => ['nullable', Rule::in(Role::NAMES)],
            'status' => ['nullable', Rule::in([User::STATUS_ACTIVE, User::STATUS_DISABLED])],
        ]), fn ($value) => $value !== null && $value !== '');

        $users = User::query()
            ->with(['role', 'absences' => fn ($q) => $q->whereNull('end_date')->with('oic:id,full_name'),
                'oicPeriods' => fn ($q) => $q->whereNull('end_date')->with('absentReviewer:id,full_name')])
            ->when($filters['search'] ?? null, fn (Builder $q, string $term) => $q->where(fn (Builder $q) => $q
                ->where('full_name', 'like', "%{$term}%")
                ->orWhere('email', 'like', "%{$term}%")))
            ->when($filters['role'] ?? null, fn (Builder $q, string $role) => $q->withRole($role))
            ->when($filters['status'] ?? null, fn (Builder $q, string $status) => $q->where('status', $status))
            ->orderBy('role_id')
            ->orderBy('full_name')
            ->get();

        $chief = User::activeDivisionChief();

        return Inertia::render('Admin/Users/Index', [
            'summary' => $this->summary(),
            'users' => $users->map(fn (User $u) => $this->row($u)),
            'filters' => (object) $filters,
            'roleOptions' => collect(Role::NAMES)->mapWithKeys(fn (string $name) => [$name => Role::LABELS[$name]]),
            'addableRoles' => collect(UserAccountService::ADDABLE_ROLES)->mapWithKeys(fn (string $name) => [$name => Role::LABELS[$name]]),
            'divisionChief' => $chief ? [
                'id' => $chief->id,
                'name' => $chief->full_name,
                'waiting' => $this->divisionChief->waitingAtLevelThree(),
            ] : null,
        ]);
    }

    /**
     * Add Account. A Division Chief (L3) replaces the active one, once confirmed.
     */
    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'string', 'email', 'max:255', $this->emailDomainRule(), $this->unusedEmailRule()],
            'full_name' => ['required', 'string', 'max:150'],
            'role' => ['required', Rule::in(UserAccountService::ADDABLE_ROLES)],
            'confirm_replace' => ['boolean'],
        ], [
            'full_name.required' => 'Enter the temporary full name.',
            'role.required' => 'Choose a role.',
        ]);

        $replacing = $validated['role'] === Role::DIVISION_CHIEF ? User::activeDivisionChief() : null;
        if ($replacing && ! $request->boolean('confirm_replace')) {
            throw ValidationException::withMessages(['role' => "{$replacing->full_name} is the Division Chief (L3). Confirm the replacement to continue."]);
        }

        ['user' => $user, 'handover' => $handover] = $this->accounts->add(
            $request->user(),
            $validated['email'],
            $validated['full_name'],
            Role::where('name', $validated['role'])->firstOrFail(),
        );

        $message = "Account added. {$user->full_name} can now sign in with Google using {$user->email}.";
        if ($handover) {
            $message .= " {$user->full_name} is now the Division Chief (L3): {$handover['moved']} "
                .($handover['moved'] === 1 ? 'document' : 'documents').' waiting for Level 3 review moved to them'
                .($handover['returned'] ? ", and {$handover['returned']} returned to their submitters" : '').'.';
        }

        return redirect()->route('users.index')->with('success', $message);
    }

    /**
     * Edit an account's email address and, before its first login, its full name.
     */
    public function update(Request $request, User $user): RedirectResponse
    {
        if ($user->isSuperAdmin()) {
            $this->deny('Super Admin accounts cannot be edited here.');
        }

        $validated = $request->validate([
            'email' => ['required', 'string', 'email', 'max:255', $this->emailDomainRule(), $this->unusedEmailRule($user)],
            'full_name' => ['required', 'string', 'max:150'],
        ]);

        if ($validated['full_name'] !== $user->full_name && $user->last_login_at !== null) {
            throw ValidationException::withMessages(['full_name' => 'The full name can only be changed before the first login.']);
        }

        $this->accounts->edit($request->user(), $user, $validated['email'], $validated['full_name']);

        return redirect()->route('users.index')->with('success', 'Account updated.');
    }

    /**
     * @return array<string, mixed>
     */
    private function row(User $user): array
    {
        $absence = $user->absences->first();
        $covering = $user->oicPeriods->first();

        return [
            'id' => $user->id,
            'name' => $user->full_name,
            'email' => $user->email,
            'role' => $user->roleName(),
            'role_label' => $user->roleLabel(),
            'status' => $user->status,
            'super_admin_type' => $user->super_admin_type,
            'is_super_admin' => $user->isSuperAdmin(),
            'last_login_at' => $user->last_login_at,
            // An open OIC period: who covers for this account, or whom this account covers.
            'oic' => $absence?->oic?->full_name,
            'oic_for' => $covering?->absentReviewer?->full_name,
        ];
    }

    /**
     * Active accounts per role, and disabled accounts.
     *
     * @return list<array{title: ?string, items: list<array<string, mixed>>}>
     */
    private function summary(): array
    {
        $active = User::active()->with('role')->get()->countBy(fn (User $u) => $u->roleName());

        return [[
            'title' => null,
            'items' => [
                ...collect(Role::NAMES)->map(fn (string $name) => [
                    'key' => 'role', 'label' => Role::LABELS[$name], 'value' => (int) ($active[$name] ?? 0), 'unit' => 'active',
                ])->all(),
                ['key' => 'disabled', 'label' => 'Disabled', 'value' => User::where('status', User::STATUS_DISABLED)->count(), 'unit' => null],
            ],
        ]];
    }

    private function emailDomainRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) {
            if (is_string($value) && ! UserAccountService::emailAllowed($value)) {
                $fail('Use a DOST email address or a personal Gmail address.');
            }
        };
    }

    /**
     * An email address is used once, by any account, active or disabled.
     * The message names the account that has it.
     */
    private function unusedEmailRule(?User $except = null): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($except) {
            $existing = User::with('role')
                ->whereRaw('lower(email) = ?', [strtolower((string) $value)])
                ->when($except, fn (Builder $q) => $q->whereKeyNot($except->id))
                ->first();
            if ($existing) {
                $fail("{$value} is already used by {$existing->full_name} ({$existing->roleLabel()}, {$existing->status}). To give this account a different role, use Change Role.");
            }
        };
    }
}
