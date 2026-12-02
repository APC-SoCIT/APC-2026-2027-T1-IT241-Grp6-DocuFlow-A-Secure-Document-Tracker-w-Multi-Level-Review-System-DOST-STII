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
 * its address). Attachments of replaced versions (cancelled and corrected)
 * and of cancelled documents don't count. For a resubmission it also spots
 * that nothing changed since the last submission.
 */
class DuplicateCheckService
{
    /**
     * Check what is about to be submitted.
     *
     * @param  string  $source  'link' or 'file' (the form's choice)
     * @param  list<string>  $links
     * @param  list<UploadedFile>  $files
     * @param  Document|null  $except  The document being (re)submitted, never its own duplicate.
     * @param  Collection<int, Attachment>|null  $previous  For a resubmission: the submission it follows, to spot "nothing changed".
     */
    public function check(string $source, array $links, array $files, ?Document $except = null, ?Collection $previous = null): DuplicateCheck
    {
        [$hashes, $unchecked] = $source === 'file' ? $this->hashUploads($files) : [[], []];
        $fileIds = $source === 'link'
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
            $files->pluck('content_hash')->filter()->values()->all(),
            $kept->where('kind', Attachment::KIND_LINK)->map(fn (Attachment $a) => $a->duplicateKey())->filter()->values()->all(),
            $files->whereNull('content_hash')->pluck('file_name')->values()->all(),
            $except,
            $previous,
        );
    }

    /**
     * For each hash or Google file ID found on another document, the
     * earliest such document.
     *
     * @param  list<string>  $hashes
     * @param  list<string>  $googleFileIds
     * @return array<string, Document>
     */
    public function findMatches(array $hashes, array $googleFileIds, ?Document $except = null): array
    {
        $candidates = collect();

        if ($hashes !== []) {
            $candidates = $candidates->merge($this->countedAttachments($except)->whereIn('content_hash', $hashes)->get());
        }
        foreach (array_unique($googleFileIds) as $id) {
            $candidates = $candidates->merge($this->countedAttachments($except)
                ->where('kind', Attachment::KIND_LINK)
                // A wide match ("_" matches any character); the exact ID is checked below.
                ->where('link_url', 'like', '%/d/'.$id.'%')
                ->get()
                ->filter(fn (Attachment $a) => $a->duplicateKey() === $id));
        }

        $matches = [];
        foreach ($candidates->sortBy(fn (Attachment $a) => $a->version->document_id) as $attachment) {
            $matches[$attachment->duplicateKey()] ??= $attachment->version->document;
        }

        return $matches;
    }

    /**
     * Attachments that count for the duplicate check: not on a replaced
     * version, not on a cancelled document, and not on $except.
     */
    private function countedAttachments(?Document $except)
    {
        return Attachment::query()
            ->with('version.document')
            ->whereHas('version', fn ($v) => $v
                ->whereNull('replaced_at')
                ->whereHas('document', fn ($d) => $d
                    ->where('status', '!=', Document::STATUS_CANCELLED)
                    ->when($except, fn ($q) => $q->whereKeyNot($except->id))));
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

        $matches = $this->findMatches($hashes, $fileIds, $except);
        $first = collect($matches)->sortBy('id')->first();

        return new DuplicateCheck(
            $first,
            false,
            $unchecked,
            array_map(fn (Document $d) => $d->reference_number, $matches),
        );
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
        $kind = $hashes !== [] ? Attachment::KIND_FILE : Attachment::KIND_LINK;
        $old = $previous->where('kind', $kind)->map(fn (Attachment $a) => $a->duplicateKey());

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
