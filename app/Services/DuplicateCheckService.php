<?php

namespace App\Services;

use App\Models\Attachment;
use App\Models\Document;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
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
     * @param  Document|null  $except  The document being (re)submitted, never its own duplicate.
     * @param  Collection<int, Attachment>|null  $previous  For a resubmission: the submission it replaces, to spot "nothing changed".
     */
    public function check(string $kind, array $links, array $files, ?Document $except = null, ?Collection $previous = null): DuplicateCheck
    {
        [$hashes, $unchecked] = $kind === Attachment::KIND_FILE ? $this->hashUploads($files) : [[], []];
        $fileIds = $kind === Attachment::KIND_LINK
            ? array_values(array_filter(array_map(Attachment::googleFileIdFrom(...), $links)))
            : [];

        return $this->checkKeys($hashes, $fileIds, $unchecked, $except, $previous);
    }

    /**
     * Check attachments that are kept as they are (already stored, with
     * their hash or Google file ID).
     *
     * @param  Collection<int, Attachment>  $kept
     * @param  Collection<int, Attachment>|null  $previous
     */
    public function checkKept(Collection $kept, Document $except, ?Collection $previous = null): DuplicateCheck
    {
        $files = $kept->where('kind', Attachment::KIND_FILE);

        return $this->checkKeys(
            $files->pluck('hash')->filter()->values()->all(),
            $kept->where('kind', Attachment::KIND_LINK)->pluck('google_file_id')->filter()->values()->all(),
            $files->whereNull('hash')->pluck('file_name')->values()->all(),
            $except,
            $previous,
        );
    }

    /**
     * The earliest other document with one of these files or Google files.
     * Cancelled documents are left out: their submission was withdrawn.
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
            ->whereHas('document', fn ($q) => $q->where('status', '!=', Document::STATUS_CANCELLED))
            ->orderBy('document_id')
            ->first()
            ?->document;
    }

    /**
     * Whether the new files (or links) are exactly those of the document's
     * latest submission.
     *
     * @param  list<string>  $hashes
     * @param  list<string>  $fileIds
     */
    public function sameAsLastRevision(Document $document, array $hashes, array $fileIds): bool
    {
        return $this->sameAs($document->latestAttachments(), $hashes, $fileIds);
    }

    /**
     * @param  list<string>  $hashes
     * @param  list<string>  $fileIds
     * @param  list<string>  $unchecked
     * @param  Collection<int, Attachment>|null  $previous
     */
    private function checkKeys(array $hashes, array $fileIds, array $unchecked, ?Document $except, ?Collection $previous): DuplicateCheck
    {
        // With a file left unchecked, "the same as before" can't be told.
        if ($previous !== null && $unchecked === [] && $this->sameAs($previous, $hashes, $fileIds)) {
            return new DuplicateCheck(unchanged: true);
        }

        return new DuplicateCheck($this->findDuplicate($hashes, $fileIds, $except), false, $unchecked);
    }

    /**
     * The same set of files (by hash) or Google files (by ID) as $previous.
     *
     * @param  Collection<int, Attachment>  $previous
     * @param  list<string>  $hashes
     * @param  list<string>  $fileIds
     */
    private function sameAs(Collection $previous, array $hashes, array $fileIds): bool
    {
        $new = $hashes !== [] ? $hashes : $fileIds;
        $old = $hashes !== []
            ? $previous->where('kind', Attachment::KIND_FILE)->pluck('hash')
            : $previous->where('kind', Attachment::KIND_LINK)->pluck('google_file_id');

        // Every old one must be known, and the kinds must match.
        if ($new === [] || $old->count() !== $previous->count() || $old->contains(null)) {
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
