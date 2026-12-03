<?php

namespace App\Services;

use App\Models\Attachment;
use App\Models\Document;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Spots a submission that was probably submitted before: an uploaded or
 * linked file with the same SHA-256 hash, or a link to the same Google file
 * (the ID in its address). A link that could not be read is left out.
 * Attachments of replaced versions (cancelled and corrected) and of cancelled
 * documents don't count. For a resubmission it also spots that nothing
 * changed since the last submission.
 */
class DuplicateCheckService
{
    /**
     * Check what is about to be submitted.
     *
     * @param  string  $source  'link' or 'file' (the form's choice)
     * @param  array<int, string>  $links
     * @param  list<UploadedFile>  $files
     * @param  Document|null  $except  The document being (re)submitted, never its own duplicate.
     * @param  Collection<int, Attachment>|null  $previous  For a resubmission: the submission it follows, to spot "nothing changed".
     * @param  array<int, LinkCheck>  $checks  What Google Drive said about each link, with the same keys.
     */
    public function check(string $source, array $links, array $files, ?Document $except = null, ?Collection $previous = null, array $checks = []): DuplicateCheck
    {
        if ($source === 'file') {
            [$hashes, $unchecked] = $this->hashUploads($files);
            $items = array_map(fn (string $hash) => $this->item(Attachment::KIND_FILE, $hash), $hashes);

            return $this->checkItems($items, $unchecked, $unchecked === [], $except, $previous);
        }

        $items = [];
        $unchecked = [];
        foreach ($links as $i => $url) {
            $check = $checks[$i] ?? new LinkCheck(Attachment::CHECK_CHECKED);
            $items[] = $this->item(Attachment::KIND_LINK, $check->contentHash, Attachment::googleFileIdFrom($url), $check->isChecked());
            if (! $check->isChecked()) {
                $unchecked[] = $url;
            }
        }

        return $this->checkItems($items, $unchecked, true, $except, $previous);
    }

    /**
     * Check files that are kept as they are (already stored, with their hash).
     *
     * @param  Collection<int, Attachment>  $kept
     * @param  Collection<int, Attachment>|null  $previous
     */
    public function checkKept(Collection $kept, Document $except, ?Collection $previous = null): DuplicateCheck
    {
        $unchecked = $kept->whereNull('content_hash')->pluck('file_name')->values()->all();
        $items = $kept->whereNotNull('content_hash')->toBase()->map(fn (Attachment $a) => $this->itemOf($a))->values()->all();

        return $this->checkItems($items, $unchecked, $unchecked === [], $except, $previous);
    }

    /**
     * For each hash or Google file ID found on another document, the
     * earliest such document.
     *
     * @param  list<string>  $hashes
     * @param  list<string>  $googleFileIds
     * @return array<string, Document>
     */
    private function findMatches(array $hashes, array $googleFileIds, ?Document $except): array
    {
        $found = [];

        // A linked file and an uploaded one can be the same file.
        if ($hashes !== []) {
            foreach ($this->countedAttachments($except)->whereIn('content_hash', $hashes)->get() as $attachment) {
                $found[$attachment->content_hash][] = $attachment->version->document;
            }
        }
        foreach (array_unique($googleFileIds) as $id) {
            $attachments = $this->countedAttachments($except)
                ->where('kind', Attachment::KIND_LINK)
                // A wide match ("_" matches any character); the exact ID is checked below.
                ->where('link_url', 'like', '%'.$id.'%')
                ->get()
                ->filter(fn (Attachment $a) => Attachment::googleFileIdFrom((string) $a->link_url) === $id);
            foreach ($attachments as $attachment) {
                $found[$id][] = $attachment->version->document;
            }
        }

        return array_map(fn (array $documents) => collect($documents)->sortBy('id')->first(), $found);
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
     * One link or file to compare.
     *
     * @param  bool  $checked  False for a link that could not be read: it gets no duplicate check.
     * @return array{kind: string, hash: ?string, id: ?string, checked: bool}
     */
    private function item(string $kind, ?string $hash, ?string $id = null, bool $checked = true): array
    {
        return ['kind' => $kind, 'hash' => $hash, 'id' => $id, 'checked' => $checked];
    }

    /**
     * @return array{kind: string, hash: ?string, id: ?string, checked: bool}
     */
    private function itemOf(Attachment $attachment): array
    {
        return $this->item(
            $attachment->kind,
            $attachment->content_hash,
            $attachment->isLink() ? Attachment::googleFileIdFrom((string) $attachment->link_url) : null,
        );
    }

    /**
     * @param  list<array{kind: string, hash: ?string, id: ?string, checked: bool}>  $items
     * @param  list<string>  $unchecked
     * @param  bool  $allKnown  Whether everything submitted is in $items; otherwise "the same as before" can't be told.
     * @param  Collection<int, Attachment>|null  $previous
     */
    private function checkItems(array $items, array $unchecked, bool $allKnown, ?Document $except, ?Collection $previous): DuplicateCheck
    {
        if ($previous !== null && $allKnown && $this->sameAs($previous, $items)) {
            return new DuplicateCheck(unchanged: true, unchecked: $unchecked);
        }

        $checked = collect($items)->where('checked', true);
        $matches = $this->findMatches(
            $checked->pluck('hash')->filter()->values()->all(),
            $checked->pluck('id')->filter()->values()->all(),
            $except,
        );
        $first = collect($matches)->sortBy('id')->first();

        return new DuplicateCheck(
            $first,
            false,
            $unchecked,
            array_map(fn (Document $d) => $d->reference_number, $matches),
        );
    }

    /**
     * The same set of files or links as $previous: by their content or, for a
     * link whose content isn't known, by the Google file ID.
     *
     * @param  Collection<int, Attachment>  $previous
     * @param  list<array{kind: string, hash: ?string, id: ?string, checked: bool}>  $items
     */
    private function sameAs(Collection $previous, array $items): bool
    {
        $old = $previous->toBase()->map(fn (Attachment $a) => $this->itemOf($a))->values();
        if ($items === [] || $old->count() !== count($items)) {
            return false;
        }

        foreach ($items as $item) {
            $match = $old->search(fn (array $o) => $o['kind'] === $item['kind'] && ($o['hash'] !== null && $item['hash'] !== null
                ? $o['hash'] === $item['hash']
                : $o['id'] !== null && $o['id'] === $item['id']));
            if ($match === false) {
                return false;
            }
            $old->forget($match);
        }

        return true;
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
