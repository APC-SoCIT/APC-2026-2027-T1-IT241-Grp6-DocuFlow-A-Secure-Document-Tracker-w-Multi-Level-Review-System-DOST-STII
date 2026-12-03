<?php

namespace App\Services;

use App\Models\Document;

/**
 * The result of checking a submission's links or files for duplicates.
 */
final readonly class DuplicateCheck
{
    /**
     * @param  Document|null  $duplicateOf  The earliest other document with the same file or Google file.
     * @param  bool  $unchanged  A resubmission with exactly the same files or links as the last submission.
     * @param  list<string>  $unchecked  Files and links that couldn't be read, so weren't checked.
     * @param  array<string, string>  $matches  Each matching file hash or Google file ID => the reference number it matched.
     */
    public function __construct(
        public ?Document $duplicateOf = null,
        public bool $unchanged = false,
        public array $unchecked = [],
        public array $matches = [],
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
     * The reference number an attachment with these keys (its hash, its
     * Google file ID) matched, saved on it when the submitter submits anyway.
     *
     * @param  list<string>  $keys
     */
    public function referenceFor(array $keys): ?string
    {
        foreach ($keys as $key) {
            if (isset($this->matches[$key])) {
                return $this->matches[$key];
            }
        }

        return null;
    }
}
