<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One Google Workspace link or one uploaded file of a submission: the
 * original (revision_id null) or a resubmission.
 */
#[Fillable([
    'document_id',
    'revision_id',
    'kind',
    'url',
    'file_path',
    'file_name',
    'file_size',
    'hash',
    'google_file_id',
])]
class Attachment extends Model
{
    public const KIND_LINK = 'link';
    public const KIND_FILE = 'file';

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'file_size' => 'integer',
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
     * The ID in a Google Workspace link: the part after /d/, or ?id= in an
     * older Drive "open" link.
     */
    public static function googleFileIdFrom(string $url): ?string
    {
        return preg_match('#/d/([\w-]+)#', $url, $m) || preg_match('#[?&]id=([\w-]+)#', $url, $m)
            ? $m[1]
            : null;
    }

    /**
     * Embeddable URL for a Google Workspace link (its /preview form, no API
     * key needed), or null when the link isn't in a recognised shape.
     */
    public function googlePreviewUrl(): ?string
    {
        $url = (string) $this->url;

        // docs.google.com/document/d/ID/edit, drive.google.com/file/d/ID/view, ...
        if (preg_match('#^(https?://(?:docs|drive)\.google\.com/(?:document|spreadsheets|presentation|file)/d/[\w-]+)#', $url, $m)) {
            return $m[1].'/preview';
        }

        // drive.google.com/open?id=ID
        if (preg_match('#^https?://drive\.google\.com/open\?(?:.*&)?id=([\w-]+)#', $url, $m)) {
            return 'https://drive.google.com/file/d/'.$m[1].'/preview';
        }

        return null;
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class);
    }

    public function revision(): BelongsTo
    {
        return $this->belongsTo(DocumentRevision::class, 'revision_id');
    }
}
