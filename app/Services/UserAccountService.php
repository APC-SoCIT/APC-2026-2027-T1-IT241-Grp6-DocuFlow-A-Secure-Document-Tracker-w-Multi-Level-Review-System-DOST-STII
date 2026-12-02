<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * UC-03.2: adding and editing accounts.
 */
class UserAccountService
{
    // The roles a new account can have. Super Admin accounts are never added here.
    public const ADDABLE_ROLES = [
        Role::DOCUMENT_SOURCE,
        Role::IMMEDIATE_SUPERVISOR,
        Role::SECTION_HEAD,
        Role::DIVISION_CHIEF,
    ];

    public function __construct(
        private AuditService $audit,
        private DivisionChiefService $divisionChief,
    ) {}

    /**
     * A DOST address (dost.gov.ph or one of its subdomains) or a personal
     * Gmail address. Demo addresses (docuflow.test) only outside production.
     */
    public static function emailAllowed(string $email): bool
    {
        $domain = strtolower((string) substr(strrchr($email, '@') ?: '', 1));

        return $domain === 'gmail.com'
            || $domain === 'dost.gov.ph'
            || str_ends_with($domain, '.dost.gov.ph')
            || ($domain === 'docuflow.test' && ! app()->isProduction());
    }

    /**
     * Add an active account (no password: it signs in with Google). Adding
     * a Division Chief (L3) replaces the current one.
     *
     * @return array{user: User, handover: array{old: ?User, moved: int, returned: int}|null}
     */
    public function add(User $actor, string $email, string $fullName, Role $role): array
    {
        return DB::transaction(function () use ($actor, $email, $fullName, $role) {
            $user = User::create([
                'email' => $email,
                'full_name' => $fullName,
                'role_id' => $role->id,
                'status' => User::STATUS_ACTIVE,
            ]);

            $this->audit->record(AuditLog::ACCOUNT_ADDED, $actor, target: $user,
                new: ['email' => $email, 'full_name' => $fullName, 'role' => $role->name, 'status' => User::STATUS_ACTIVE]);

            $handover = $role->name === Role::DIVISION_CHIEF ? $this->divisionChief->handover($user, $actor) : null;

            return ['user' => $user, 'handover' => $handover];
        });
    }

    /**
     * Change the email address and, before the account's first login, the
     * full name.
     */
    public function edit(User $actor, User $user, string $email, string $fullName): void
    {
        DB::transaction(function () use ($actor, $user, $email, $fullName) {
            $old = $user->only(['email', 'full_name']);
            $user->update(['email' => $email, 'full_name' => $fullName]);
            $new = $user->only(['email', 'full_name']);

            $changed = array_keys(array_diff_assoc($new, $old));
            if ($changed !== []) {
                $this->audit->record(AuditLog::ACCOUNT_EDITED, $actor, target: $user,
                    old: array_intersect_key($old, array_flip($changed)),
                    new: array_intersect_key($new, array_flip($changed)));
            }
        });
    }
}
