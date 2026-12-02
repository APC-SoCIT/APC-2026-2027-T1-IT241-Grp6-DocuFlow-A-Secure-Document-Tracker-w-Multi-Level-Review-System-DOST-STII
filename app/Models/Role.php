<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['name'])]
class Role extends Model
{
    public const DOCUMENT_SOURCE = 'Document Source';

    public const IMMEDIATE_SUPERVISOR = 'Immediate Supervisor';

    public const SECTION_HEAD = 'Section Head';

    public const DIVISION_CHIEF = 'Division Chief';

    public const SUPER_ADMIN = 'Super Admin';

    public const NAMES = [
        self::DOCUMENT_SOURCE,
        self::IMMEDIATE_SUPERVISOR,
        self::SECTION_HEAD,
        self::DIVISION_CHIEF,
        self::SUPER_ADMIN,
    ];

    // How each role is shown in the UI.
    public const LABELS = [
        self::DOCUMENT_SOURCE => 'Document Source',
        self::IMMEDIATE_SUPERVISOR => 'Immediate Supervisor (L1)',
        self::SECTION_HEAD => 'Section Head (L2)',
        self::DIVISION_CHIEF => 'Division Chief (L3)',
        self::SUPER_ADMIN => 'Super Admin',
    ];

    // The review level each reviewer role works at.
    public const REVIEW_LEVELS = [
        self::IMMEDIATE_SUPERVISOR => 1,
        self::SECTION_HEAD => 2,
        self::DIVISION_CHIEF => 3,
    ];

    public $timestamps = false;

    public function label(): string
    {
        return self::LABELS[$this->name] ?? $this->name;
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }
}
