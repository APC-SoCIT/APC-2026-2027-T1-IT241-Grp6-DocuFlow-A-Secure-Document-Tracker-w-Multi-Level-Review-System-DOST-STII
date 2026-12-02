<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One AI knowledge entry. It comes from exactly one source: a reviewer's
 * marked remarks (source_review_id) or an AI suggestion
 * (source_suggestion_id).
 */
#[Fillable([
    'source_review_id',
    'source_suggestion_id',
    'document_type_id',
    'decided_by_id',
    'review_level',
    'entry_type',
    'knowledge_text',
    'status',
    'decided_at',
])]
class AiKnowledge extends Model
{
    public const ENTRY_MARKED_REMARK = 'Marked remark';

    public const ENTRY_MODIFIED_SUGGESTION = 'Modified suggestion';

    public const ENTRY_FLAGGED_SUGGESTION = 'Flagged suggestion';

    public const STATUS_PENDING = 'Pending';

    public const STATUS_ACTIVE = 'Active';

    public const STATUS_DISABLED = 'Disabled';

    public const STATUS_REJECTED = 'Rejected';

    protected $table = 'ai_knowledge';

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
            'decided_at' => 'datetime',
        ];
    }

    public function sourceReview(): BelongsTo
    {
        return $this->belongsTo(Review::class, 'source_review_id');
    }

    public function sourceSuggestion(): BelongsTo
    {
        return $this->belongsTo(AiSuggestion::class, 'source_suggestion_id');
    }

    public function documentType(): BelongsTo
    {
        return $this->belongsTo(DocumentType::class);
    }

    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by_id');
    }
}
