<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['document_version_id', 'review_level', 'status', 'preliminary_remarks'])]
class AiFeedback extends Model
{
    public const STATUS_GENERATED = 'Generated';

    public const STATUS_AI_OFF = 'AI off';

    public const STATUS_AI_UNAVAILABLE = 'AI unavailable';

    public const STATUS_TYPE_NOT_SELECTED = 'Type not selected';

    public const STATUS_NO_READABLE_FILE = 'No readable file';

    protected $table = 'ai_feedback';

    // Only created_at.
    public const UPDATED_AT = null;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'review_level' => 'integer',
        ];
    }

    public function version(): BelongsTo
    {
        return $this->belongsTo(DocumentVersion::class, 'document_version_id');
    }

    public function suggestions(): HasMany
    {
        return $this->hasMany(AiSuggestion::class);
    }
}
