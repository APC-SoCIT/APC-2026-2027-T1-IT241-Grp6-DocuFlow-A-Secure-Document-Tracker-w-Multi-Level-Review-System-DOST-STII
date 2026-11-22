<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One resubmission of a returned document, with its own links or files.
 * The google_workspace_link, file_path and file_name columns are no longer
 * used: links and files are in the attachments table.
 */
#[Fillable([
    'document_id',
    'revision_number',
    'change_note',
    'submitted_by',
])]
class DocumentRevision extends Model
{
    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'revision_number' => 'integer',
        ];
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class);
    }

    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(Review::class, 'revision_id');
    }

    /**
     * The links or files of this resubmission.
     */
    public function attachments(): HasMany
    {
        return $this->hasMany(Attachment::class, 'revision_id')->orderBy('id');
    }
}
