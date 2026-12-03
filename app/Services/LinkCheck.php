<?php

namespace App\Services;

use App\Models\Attachment;

/**
 * What Google Drive said about one link.
 */
final readonly class LinkCheck
{
    /**
     * @param  string  $result  One of the Attachment::CHECK_ constants.
     * @param  string|null  $contentHash  SHA-256 of the content, when it could be read.
     * @param  string|null  $fileName  The file's title in Google.
     * @param  string|null  $error  Why the link can't be used at all.
     */
    public function __construct(
        public string $result,
        public ?string $contentHash = null,
        public ?string $mimeType = null,
        public ?string $fileName = null,
        public ?string $error = null,
    ) {}

    public function isChecked(): bool
    {
        return $this->result === Attachment::CHECK_CHECKED;
    }

    /**
     * The columns of the link's attachment row.
     *
     * @return array<string, string|null>
     */
    public function row(): array
    {
        return [
            'check_result' => $this->result,
            'content_hash' => $this->contentHash,
            'mime_type' => $this->mimeType,
            'file_name' => $this->fileName,
        ];
    }
}
