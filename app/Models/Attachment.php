<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One Google Workspace link or one uploaded file of a document version.
 */
#[Fillable([
    'document_version_id',
    'kind',
    'link_url',
    'file_path',
    'file_name',
    'mime_type',
    'size_bytes',
    'content_hash',
    'check_result',
    'duplicate_reference',
])]
class Attachment extends Model
{
    public const KIND_LINK = 'Link';

    public const KIND_FILE = 'File';

    public const CHECK_CHECKED = 'Checked';

    public const CHECK_NOT_SHARED = 'Not shared';

    public const CHECK_UNREADABLE = 'Unreadable';

    public const CHECK_GOOGLE_UNREACHABLE = 'Google unreachable';

    public $timestamps = false;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'size_bytes' => 'integer',
        ];
    }

    public function isLink(): bool
    {
        return $this->kind === self::KIND_LINK;
    }

    /**
     * The uploaded file's extension in lower case (pdf, docx or xlsx), or null for a link.
     */
    public function extension(): ?string
    {
        return $this->isLink() ? null : strtolower(pathinfo((string) $this->file_path, PATHINFO_EXTENSION));
    }

    /**
     * The ID in a Google link: the part after /d/ in its path, or ?id= in a
     * Drive "open" link.
     */
    public static function googleFileIdFrom(string $url): ?string
    {
        if (preg_match('#/d/([\w-]+)#', (string) parse_url($url, PHP_URL_PATH), $m)) {
            return $m[1];
        }
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        return is_string($query['id'] ?? null) && preg_match('#^[\w-]+$#', $query['id']) ? $query['id'] : null;
    }

    /**
     * What the duplicate check compares: the SHA-256 hash of the content and,
     * for a link, the Google file ID. A key that isn't known is left out.
     *
     * @param  array<string, mixed>|null  $row  An attachment row not saved yet; this attachment when null.
     * @return list<string>
     */
    public function duplicateKeys(?array $row = null): array
    {
        $row ??= $this->attributesToArray();

        return array_values(array_filter([
            $row['content_hash'] ?? null,
            $row['kind'] === self::KIND_LINK ? self::googleFileIdFrom((string) $row['link_url']) : null,
        ]));
    }

    /**
     * Embeddable URL for a Google Workspace link (its /preview form, no API
     * key needed), or null when the link isn't in a recognised shape.
     */
    public function googlePreviewUrl(): ?string
    {
        $url = (string) $this->link_url;

        // docs.google.com/document/d/ID/edit, drive.google.com/file/d/ID/view, ...
        if (preg_match('#^(https?://(?:docs|drive)\.google\.com/(?:document|spreadsheets|presentation|file)/d/[\w-]+)#', $url, $m)) {
            return $m[1].'/preview';
        }

        // drive.google.com/open?id=ID
        if (preg_match('#^https?://drive\.google\.com/open\?#', $url) && ($id = self::googleFileIdFrom($url))) {
            return 'https://drive.google.com/file/d/'.$id.'/preview';
        }

        return null;
    }

    public function version(): BelongsTo
    {
        return $this->belongsTo(DocumentVersion::class, 'document_version_id');
    }
}
