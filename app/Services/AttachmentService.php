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

    public const ALLOWED_HOSTS = ['docs.google.com', 'drive.google.com'];

    public const LINK_RULE_MESSAGE = 'Use a Google Docs, Sheets, or Slides link, or a Google Drive link to a PDF, Word (DOCX), or Excel (XLSX) file.';

    /**
     * A Google Docs, Sheets or Slides link (https://docs.google.com/
     * document|spreadsheets|presentation/d/{id}...) or a Google Drive file
     * link. Nothing else (no Forms or folders).
     */
    public static function isGoogleWorkspaceUrl(string $url): bool
    {
        return self::isDriveFileUrl($url)
            || (self::hasHost($url, 'docs.google.com')
                && preg_match('#^/(document|spreadsheets|presentation)/d/[\w-]+#', (string) parse_url($url, PHP_URL_PATH)) === 1);
    }

    /**
     * A Google Drive file link: https://drive.google.com/file/d/{id}... or
     * https://drive.google.com/open?id={id}. Its address doesn't tell what
     * kind of file it is.
     */
    public static function isDriveFileUrl(string $url): bool
    {
        if (! self::hasHost($url, 'drive.google.com')) {
            return false;
        }
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $path = (string) parse_url($url, PHP_URL_PATH);

        return preg_match('#^/file/d/[\w-]+#', $path) === 1
            || ($path === '/open' && is_string($query['id'] ?? null) && preg_match('#^[\w-]+$#', $query['id']) === 1);
    }

    private static function hasHost(string $url, string $host): bool
    {
        return in_array($host, self::ALLOWED_HOSTS, true)
            && parse_url($url, PHP_URL_SCHEME) === 'https'
            && parse_url($url, PHP_URL_HOST) === $host;
    }

    /**
     * Attachment rows for links, with what Google Drive said about each.
     *
     * @param  array<int, string>  $links
     * @param  array<int, LinkCheck>  $checks  With the same keys. Without one (demo links), the link is "Checked".
     * @return list<array<string, mixed>>
     */
    public function linkRows(array $links, array $checks = []): array
    {
        $rows = [];
        foreach ($links as $i => $url) {
            $rows[] = [
                'kind' => Attachment::KIND_LINK,
                'link_url' => trim($url),
                ...($checks[$i] ?? new LinkCheck(Attachment::CHECK_CHECKED))->row(),
            ];
        }

        return $rows;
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
