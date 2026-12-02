<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One submission of a document: version 1 is the original submission,
 * version 2 and up are resubmissions. Correcting a cancelled submission
 * keeps the version number and adds 1 to attempt_number; the cancelled row
 * gets replaced_at.
 */
#[Fillable([
    'document_id',
    'version_number',
    'attempt_number',
    'change_note',
    'unchanged_warning',
    'submitted_at',
    'replaced_at',
])]
class DocumentVersion extends Model
{
    public $timestamps = false;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'version_number' => 'integer',
            'attempt_number' => 'integer',
            'unchanged_warning' => 'boolean',
            'submitted_at' => 'datetime',
            'replaced_at' => 'datetime',
        ];
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class);
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(Attachment::class)->orderBy('id');
    }

    public function reviewAssignments(): HasMany
    {
        return $this->hasMany(ReviewAssignment::class);
    }

    public function aiFeedback(): HasMany
    {
        return $this->hasMany(AiFeedback::class);
    }
}
