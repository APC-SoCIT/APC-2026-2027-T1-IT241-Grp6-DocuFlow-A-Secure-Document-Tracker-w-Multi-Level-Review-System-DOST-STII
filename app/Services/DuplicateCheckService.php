<?php

namespace App\Services;

use App\Models\Attachment;
use App\Models\Document;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;

/**
 * Spots a submission that was probably submitted before: an uploaded file
 * with the same SHA-256 hash, or a link to the same Google file (the ID in
 * its address; reading the file itself would need the Google API). For a
 * resubmission it also spots that nothing changed since the last submission.
 */
class DuplicateCheckService
{
    /**
     * Check what is about to be submitted.
     *
     * @param  string  $kind  Attachment::KIND_LINK or Attachment::KIND_FILE
     * @param  list<string>  $links
     * @param  list<UploadedFile>  $files
     * @param  Document|null  $document  The document being resubmitted, if any.
     */
    public function check(string $kind, array $links, array $files, ?Document $document = null): DuplicateCheck
    {
        [$hashes, $unchecked] = $kind === Attachment::KIND_FILE ? $this->hashUploads($files) : [[], []];
        $fileIds = $kind === Attachment::KIND_LINK
            ? array_values(array_filter(array_map(Attachment::googleFileIdFrom(...), $links)))
            : [];

        // With a file left unchecked, "the same as before" can't be told.
        if ($document && $unchecked === [] && $this->sameAsLastRevision($document, $hashes, $fileIds)) {
            return new DuplicateCheck(unchanged: true);
        }

        return new DuplicateCheck($this->findDuplicate($hashes, $fileIds, $document), false, $unchecked);
    }

    /**
     * The earliest other document with one of these files or Google files.
     *
     * @param  list<string>  $hashes
     * @param  list<string>  $googleFileIds
     */
    public function findDuplicate(array $hashes, array $googleFileIds, ?Document $except = null): ?Document
    {
        if ($hashes === [] && $googleFileIds === []) {
            return null;
        }

        return Attachment::query()
            ->where(fn ($q) => $q->whereIn('hash', $hashes)->orWhereIn('google_file_id', $googleFileIds))
            ->when($except, fn ($q) => $q->where('document_id', '!=', $except->id))
            ->orderBy('document_id')
            ->first()
            ?->document;
    }

    /**
     * Whether the new files (or links) are exactly those of the latest
     * submission: the same set, compared by hash (or Google file ID).
     *
     * @param  list<string>  $hashes
     * @param  list<string>  $fileIds
     */
    public function sameAsLastRevision(Document $document, array $hashes, array $fileIds): bool
    {
        $latest = $document->latestAttachments();
        $new = $hashes !== [] ? $hashes : $fileIds;
        $old = $hashes !== []
            ? $latest->where('kind', Attachment::KIND_FILE)->pluck('hash')
            : $latest->where('kind', Attachment::KIND_LINK)->pluck('google_file_id');

        // Every old one must be known, and the kinds must match.
        if ($new === [] || $old->count() !== $latest->count() || $old->contains(null)) {
            return false;
        }

        return collect($new)->sort()->values()->all() === $old->sort()->values()->all();
    }

    /**
     * SHA-256 of each upload. A file that can't be read is left out of the
     * check (its name is returned in the second list) instead of blocking
     * the submission.
     *
     * @param  list<UploadedFile>  $files
     * @return array{0: list<string>, 1: list<string>}
     */
    private function hashUploads(array $files): array
    {
        $hashes = [];
        $unchecked = [];

        foreach ($files as $file) {
            try {
                $hash = hash_file('sha256', (string) $file->getRealPath());
            } catch (\Throwable) {
                $hash = false; // e.g. the upload's temporary file is gone
            }
            if ($hash === false) {
                $unchecked[] = $file->getClientOriginalName();
                Log::warning('Duplicate check skipped a file that could not be hashed.', ['file' => $file->getClientOriginalName()]);
            } else {
                $hashes[] = $hash;
            }
        }

        return [$hashes, $unchecked];
    }
}
