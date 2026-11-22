<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

#[Fillable(['name', 'email', 'password', 'role'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    public const ROLE_DOCUMENT_SOURCE = 'document_source';
    public const ROLE_L1 = 'l1';
    public const ROLE_L2 = 'l2';
    public const ROLE_L3 = 'l3';
    public const ROLE_SUPER_ADMIN = 'super_admin';

    public const SUPER_ADMIN_PRIMARY = 'primary';
    public const SUPER_ADMIN_BACKUP = 'backup';

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
        ];
    }

    /**
     * Accounts that are not disabled. Every reviewer list uses this.
     */
    public function scopeActive(Builder $query): void
    {
        $query->where('is_active', true);
    }

    public function isSuperAdmin(): bool
    {
        return $this->role === self::ROLE_SUPER_ADMIN;
    }

    /**
     * The Immediate Supervisor (L1), Section Head (L2) and Division Chief (L3).
     */
    public function isReviewer(): bool
    {
        return in_array($this->role, [self::ROLE_L1, self::ROLE_L2, self::ROLE_L3], true);
    }

    /**
     * Document Sources, L1 and L2 reviewers can submit documents; the L3 and
     * the Super Admin can't.
     */
    public function canSubmitDocuments(): bool
    {
        return in_array($this->role, [self::ROLE_DOCUMENT_SOURCE, self::ROLE_L1, self::ROLE_L2], true);
    }

    /**
     * The sidebar's sections for this account, as route names, in order.
     * Notifications are in the bell for everyone.
     *
     * @return list<string>
     */
    public function navigation(): array
    {
        return match ($this->role) {
            self::ROLE_DOCUMENT_SOURCE => ['documents.index', 'documents.create'],
            self::ROLE_L1, self::ROLE_L2 => ['reviews.index', 'documents.index', 'documents.create'],
            self::ROLE_L3 => ['reviews.index', 'documents.index', 'documents.all'],
            self::ROLE_SUPER_ADMIN => ['documents.all'],
            default => [],
        };
    }

    /**
     * Where this account lands after login: My documents, Review queue, or
     * All Documents for the Super Admin.
     */
    public function homeRoute(): string
    {
        return match (true) {
            $this->isSuperAdmin() => 'documents.all',
            $this->isReviewer() => 'reviews.index',
            default => 'documents.index',
        };
    }

    public function submittedDocuments(): HasMany
    {
        return $this->hasMany(Document::class, 'submitted_by');
    }

    public function assignedDocuments(): HasMany
    {
        return $this->hasMany(Document::class, 'assigned_reviewer_id');
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(Review::class, 'reviewer_id');
    }

    /**
     * The app's own in-system notifications. Overrides the Notifiable
     * trait's relation, which points at Laravel's notification table format.
     */
    public function notifications(): HasMany
    {
        return $this->hasMany(Notification::class);
    }
}
