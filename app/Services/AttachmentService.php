<?php

namespace App\Services;

use App\Models\Attachment;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * Turns the submitted links or uploads into attachment rows, and stores the
 * uploaded files. Uploads go to storage/app/private/documents; the database
 * keeps only their location.
 */
class AttachmentService
{
    public const MAX_LINKS = 5;

    public const MAX_FILES = 5;

    public const MAX_FILE_KB = 10 * 1024; // 10 MB per file

    public const ALLOWED_HOSTS = ['docs.google.com'];

    public const LINK_RULE_MESSAGE = 'Use a Google Docs, Sheets, or Slides link.';

    /**
     * A Google Docs, Sheets or Slides link: https://docs.google.com/
     * document|spreadsheets|presentation/d/{id}... Nothing else (no Drive
     * files, Forms or folders).
     */
    public static function isGoogleWorkspaceUrl(string $url): bool
    {
        return parse_url($url, PHP_URL_SCHEME) === 'https'
            && in_array(parse_url($url, PHP_URL_HOST), self::ALLOWED_HOSTS, true)
            && preg_match('#^/(document|spreadsheets|presentation)/d/[\w-]+#', (string) parse_url($url, PHP_URL_PATH)) === 1;
    }

    /**
     * Attachment rows for links. The link format was checked, so they are
     * "Checked"; the Google Drive sharing check comes later.
     *
     * @param  list<string>  $links
     * @return list<array<string, mixed>>
     */
    public function linkRows(array $links): array
    {
        return array_map(fn (string $url) => [
            'kind' => Attachment::KIND_LINK,
            'link_url' => trim($url),
            'check_result' => Attachment::CHECK_CHECKED,
        ], array_values($links));
    }

    /**
     * Store each upload and return its attachment row (location, original
     * name, type, size and SHA-256 hash). A file that can't be hashed is
     * still saved, marked "Unreadable". If storing one fails, the ones
     * already stored are deleted again.
     *
     * @param  list<UploadedFile>  $files
     * @return list<array<string, mixed>>
     */
    public function storeUploads(array $files): array
    {
        $rows = [];

        try {
            foreach (array_values($files) as $file) {
                try {
                    $hash = hash_file('sha256', (string) $file->getRealPath()) ?: null;
                } catch (\Throwable) {
                    $hash = null;
                }
                $path = $file->store('documents');
                if ($path === false) {
                    throw new \RuntimeException("Couldn't save {$file->getClientOriginalName()}.");
                }

                $rows[] = [
                    'kind' => Attachment::KIND_FILE,
                    'file_path' => $path,
                    'file_name' => $file->getClientOriginalName(),
                    'mime_type' => $file->getMimeType(),
                    'size_bytes' => $file->getSize(),
                    'content_hash' => $hash,
                    'check_result' => $hash ? Attachment::CHECK_CHECKED : Attachment::CHECK_UNREADABLE,
                ];
            }
        } catch (\Throwable $e) {
            $this->discard($rows);

            throw $e;
        }

        return $rows;
    }

    /**
     * Rows that copy already-stored attachments (keeping the same files).
     *
     * @param  iterable<Attachment>  $attachments
     * @return list<array<string, mixed>>
     */
    public function copyRows(iterable $attachments): array
    {
        $rows = [];
        foreach ($attachments as $a) {
            // "kept": the file belongs to an earlier version too, so a failed save never deletes it.
            $rows[] = [...$a->only(['kind', 'link_url', 'file_path', 'file_name', 'mime_type', 'size_bytes', 'content_hash', 'check_result']), 'kept' => true];
        }

        return $rows;
    }

    /**
     * Delete the stored files of rows that were never saved (the submission failed).
     *
     * @param  list<array<string, mixed>>  $rows
     */
    public function discard(array $rows): void
    {
        foreach ($rows as $row) {
            if (! empty($row['file_path']) && empty($row['kept'])) {
                Storage::delete($row['file_path']);
            }
        }
    }
}
