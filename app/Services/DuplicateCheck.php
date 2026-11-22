<?php

namespace App\Services;

use App\Models\Document;

/**
 * The result of checking a submission's links or files for duplicates.
 */
final readonly class DuplicateCheck
{
    /**
     * @param  Document|null  $duplicateOf  Another document with the same file or Google file.
     * @param  bool  $unchanged  A resubmission with exactly the same files or links as the last submission.
     * @param  list<string>  $unchecked  Files that couldn't be hashed, so weren't checked.
     */
    public function __construct(
        public ?Document $duplicateOf = null,
        public bool $unchanged = false,
        public array $unchecked = [],
    ) {}

    /**
     * Whether the submitter must confirm before it is saved.
     */
    public function needsConfirmation(): bool
    {
        return $this->unchanged || $this->duplicateOf !== null;
    }

    /**
     * The warning the form shows, or null when there is nothing to confirm.
     *
     * @return array{kind: string, reference_number?: string}|null
     */
    public function warning(): ?array
    {
        return match (true) {
            $this->unchanged => ['kind' => 'unchanged'],
            $this->duplicateOf !== null => ['kind' => 'duplicate', 'reference_number' => $this->duplicateOf->reference_number],
            default => null,
        };
    }

    /**
     * What is saved on the document once the submitter submits anyway.
     */
    public function documentWarning(): ?string
    {
        return $this->duplicateOf ? "Possible duplicate of {$this->duplicateOf->reference_number}" : null;
    }
}
