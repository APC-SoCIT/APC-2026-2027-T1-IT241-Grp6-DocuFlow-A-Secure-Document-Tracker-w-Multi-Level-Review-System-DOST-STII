<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One entry of the document type dropdown. reference_code is the CODE part
 * of a CODE-YYYY-NNNNN reference number.
 */
#[Fillable(['name', 'reference_code', 'ai_feedback_enabled'])]
class DocumentType extends Model
{
    public const REPORT = 'Report';

    public const POLICY_DRAFT = 'Policy Draft';

    public const FINANCIAL_RECORD = 'Financial Record';

    public const PROJECT_PROPOSAL = 'Project Proposal';

    public const MEMO = 'Memo';

    public const OTHER = 'Other';

    public $timestamps = false;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'ai_feedback_enabled' => 'boolean',
        ];
    }

    public function isOther(): bool
    {
        return $this->name === self::OTHER;
    }

    public function documents(): HasMany
    {
        return $this->hasMany(Document::class);
    }

    public function referenceCounters(): HasMany
    {
        return $this->hasMany(ReferenceCounter::class);
    }

    public function aiKnowledge(): HasMany
    {
        return $this->hasMany(AiKnowledge::class);
    }
}
