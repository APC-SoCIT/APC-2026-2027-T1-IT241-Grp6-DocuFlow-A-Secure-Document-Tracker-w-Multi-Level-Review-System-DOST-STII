<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['ai_feedback_id', 'review_id', 'suggestion_text', 'response', 'modified_text'])]
class AiSuggestion extends Model
{
    public const RESPONSE_ACCEPT = 'Accept';

    public const RESPONSE_MODIFY = 'Modify';

    public const RESPONSE_DISREGARD = 'Disregard';

    public const RESPONSE_FLAG = 'Flag';

    public $timestamps = false;

    public function feedback(): BelongsTo
    {
        return $this->belongsTo(AiFeedback::class, 'ai_feedback_id');
    }

    public function review(): BelongsTo
    {
        return $this->belongsTo(Review::class);
    }
}
