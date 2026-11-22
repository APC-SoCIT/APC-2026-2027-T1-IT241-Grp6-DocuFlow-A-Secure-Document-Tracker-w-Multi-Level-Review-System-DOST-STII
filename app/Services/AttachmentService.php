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
    public const MAX_LINKS = 10;

    // PHP's default max_file_uploads: more files than this are dropped
    // silently by PHP, so the form and the validation stop at it.
    public const MAX_FILES = 20;

    public const MAX_FILE_KB = 10 * 1024;          // 10 MB per file

    public const MAX_TOTAL_BYTES = 100 * 1024 * 1024; // 100 MB per submission

    public const ALLOWED_HOSTS = ['docs.google.com', 'drive.google.com'];

    public static function isGoogleWorkspaceUrl(string $url): bool
    {
        return parse_url($url, PHP_URL_SCHEME) === 'https'
            && in_array(parse_url($url, PHP_URL_HOST), self::ALLOWED_HOSTS, true);
    }

    /**
     * Attachment rows for links: each keeps its Google file ID.
     *
     * @param  list<string>  $links
     * @return list<array<string, mixed>>
     */
    public function linkRows(array $links): array
    {
        return array_map(fn (string $url) => [
            'kind' => Attachment::KIND_LINK,
            'url' => trim($url),
            'google_file_id' => Attachment::googleFileIdFrom($url),
        ], array_values($links));
    }

    /**
     * Store each upload and return its attachment row (location, original
     * name, size and SHA-256 hash). If storing one fails, the ones already
     * stored are deleted again.
     *
     * @param  list<UploadedFile>  $files
     * @return list<array<string, mixed>>
     */
    public function storeUploads(array $files): array
    {
        $rows = [];

        try {
            foreach (array_values($files) as $file) {
                $hash = hash_file('sha256', $file->getRealPath()) ?: null;
                $path = $file->store('documents');
                if ($path === false) {
                    throw new \RuntimeException("Couldn't save {$file->getClientOriginalName()}.");
                }

                $rows[] = [
                    'kind' => Attachment::KIND_FILE,
                    'file_path' => $path,
                    'file_name' => $file->getClientOriginalName(),
                    'file_size' => $file->getSize(),
                    'hash' => $hash,
                ];
            }
        } catch (\Throwable $e) {
            $this->discard($rows);

            throw $e;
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
            if (! empty($row['file_path'])) {
                Storage::delete($row['file_path']);
            }
        }
    }
}
