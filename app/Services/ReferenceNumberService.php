<?php

namespace App\Services;

use App\Models\DocumentType;
use App\Models\ReferenceCounter;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Reference numbers: CODE-YYYY-NNNNN, e.g. MEMO-2026-00004. Each document
 * type counts up from 1 every year. A number is never given out twice, even
 * when the document that had it changed type.
 */
class ReferenceNumberService
{
    /**
     * The next number for this type. Call inside a transaction: the counter
     * row stays locked until it commits, so two submissions never get the
     * same number.
     */
    public function next(DocumentType $type): string
    {
        $year = (int) now(TatService::TIMEZONE)->year;

        $counter = $this->lockedCounter($type, $year);
        $counter->increment('last_number');

        return sprintf('%s-%d-%05d', $type->reference_code, $year, $counter->last_number);
    }

    private function lockedCounter(DocumentType $type, int $year): ReferenceCounter
    {
        $find = fn () => ReferenceCounter::where('document_type_id', $type->id)
            ->where('year', $year)
            ->lockForUpdate()
            ->first();

        if ($counter = $find()) {
            return $counter;
        }

        try {
            ReferenceCounter::create(['document_type_id' => $type->id, 'year' => $year, 'last_number' => 0]);
        } catch (UniqueConstraintViolationException) {
            // Another submission created it a moment ago: use theirs.
        }

        return $find();
    }
}
