<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

#[Fillable([
    'role_id',
    'email',
    'full_name',
    'profile_photo_url',
    'status',
    'super_admin_type',
    'last_login_at',
    'password',
])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    public const STATUS_ACTIVE = 'Active';

    public const STATUS_DISABLED = 'Disabled';

    public const SUPER_ADMIN_PRIMARY = 'Primary';

    public const SUPER_ADMIN_BACKUP = 'Backup';

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'last_login_at' => 'datetime',
        ];
    }

    /**
     * Accounts that are not disabled. Every list of people who can be
     * picked uses this.
     */
    public function scopeActive(Builder $query): void
    {
        $query->where('status', self::STATUS_ACTIVE);
    }

    /**
     * Accounts with this role, by its name (e.g. Role::SECTION_HEAD).
     */
    public function scopeWithRole(Builder $query, string $name): void
    {
        $query->whereHas('role', fn (Builder $q) => $q->where('name', $name));
    }

    /**
     * The Division Chief (L3). A replaced Division Chief keeps the role
     * while disabled, so this is the active one.
     */
    public static function activeDivisionChief(): ?self
    {
        return static::active()->withRole(Role::DIVISION_CHIEF)->first();
    }

    public function roleName(): ?string
    {
        // The loaded role follows a role_id changed since it was loaded.
        if ($this->relationLoaded('role') && $this->getRelation('role')?->id !== $this->role_id) {
            $this->unsetRelation('role');
        }

        return $this->role?->name;
    }

    public function roleLabel(): ?string
    {
        return $this->role?->label();
    }

    public function hasRole(string $name): bool
    {
        return $this->roleName() === $name;
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    public function isSuperAdmin(): bool
    {
        return $this->hasRole(Role::SUPER_ADMIN);
    }

    /**
     * The Immediate Supervisor (L1), Section Head (L2) and Division Chief (L3).
     */
    public function isReviewer(): bool
    {
        return $this->reviewLevel() !== null;
    }

    /**
     * The level this account reviews at: 1, 2 or 3, or null for a
     * Document Source or Super Admin.
     */
    public function reviewLevel(): ?int
    {
        return Role::REVIEW_LEVELS[$this->roleName()] ?? null;
    }

    /**
     * Document Sources, Immediate Supervisors and Section Heads can submit
     * documents; the Division Chief and the Super Admin can't.
     */
    public function canSubmitDocuments(): bool
    {
        return in_array($this->roleName(), [Role::DOCUMENT_SOURCE, Role::IMMEDIATE_SUPERVISOR, Role::SECTION_HEAD], true);
    }

    /**
     * The open OIC period where this account is the absent reviewer.
     */
    public function openAbsence(): ?OicPeriod
    {
        return $this->absences()->whereNull('end_date')->with('oic')->latest('id')->first();
    }

    /**
     * Who is covering for this account right now, if anyone.
     */
    public function currentOic(): ?self
    {
        return $this->openAbsence()?->oic;
    }

    /**
     * Whether this account is an OIC for someone right now.
     */
    public function isOic(): bool
    {
        return $this->oicPeriods()->whereNull('end_date')->exists();
    }

    /**
     * The sidebar's sections for this account, as route names, in order.
     * Notifications are in the bell for everyone.
     *
     * @return list<string>
     */
    public function navigation(): array
    {
        return match ($this->roleName()) {
            Role::DOCUMENT_SOURCE => ['documents.index', 'documents.create'],
            Role::IMMEDIATE_SUPERVISOR, Role::SECTION_HEAD => ['reviews.index', 'documents.index', 'documents.create'],
            Role::DIVISION_CHIEF => ['reviews.index', 'documents.index', 'documents.all'],
            Role::SUPER_ADMIN => ['documents.all', 'audit-trail.index', 'users.index', 'holiday-calendar.index', 'ai-settings.index'],
            default => [],
        };
    }

    /**
     * Where this account lands after login: My documents, Review queue, or
     * the Audit Trail for the Super Admin.
     */
    public function homeRoute(): string
    {
        return match (true) {
            $this->isSuperAdmin() => 'audit-trail.index',
            $this->isReviewer() => 'reviews.index',
            default => 'documents.index',
        };
    }

    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    public function submittedDocuments(): HasMany
    {
        return $this->hasMany(Document::class, 'submitter_id');
    }

    /**
     * Documents that went to this account first, at their first review level.
     */
    public function firstReviewerOf(): HasMany
    {
        return $this->hasMany(Document::class, 'first_reviewer_id');
    }

    public function reviewAssignments(): HasMany
    {
        return $this->hasMany(ReviewAssignment::class, 'reviewer_id');
    }

    /**
     * Assignments an OIC held while covering for this account.
     */
    public function coveredAssignments(): HasMany
    {
        return $this->hasMany(ReviewAssignment::class, 'covered_reviewer_id');
    }

    /**
     * OIC periods while this account was the absent reviewer.
     */
    public function absences(): HasMany
    {
        return $this->hasMany(OicPeriod::class, 'absent_reviewer_id');
    }

    /**
     * OIC periods where this account is the OIC.
     */
    public function oicPeriods(): HasMany
    {
        return $this->hasMany(OicPeriod::class, 'oic_id');
    }

    /**
     * The app's own notifications. Overrides the Notifiable trait's
     * relation, which points at Laravel's notification table format.
     */
    public function notifications(): HasMany
    {
        return $this->hasMany(Notification::class, 'receiver_id');
    }
}
