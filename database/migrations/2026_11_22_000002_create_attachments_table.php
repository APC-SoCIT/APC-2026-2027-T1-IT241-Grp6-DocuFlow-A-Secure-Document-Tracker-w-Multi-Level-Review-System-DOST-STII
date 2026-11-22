<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * Several links or several files per submission. Each attachment belongs to
 * the original submission (revision_id null) or to one resubmission.
 *
 * The existing single link or file on documents and document_revisions is
 * copied here. Those old columns (google_workspace_link, file_path,
 * file_name) are kept for now but are no longer read or written.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('attachments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('document_id')->constrained()->cascadeOnDelete();
            // Null = the original submission.
            $table->foreignId('revision_id')->nullable()->constrained('document_revisions')->cascadeOnDelete();
            $table->string('kind', 10); // link or file
            $table->text('url')->nullable();
            $table->string('file_path')->nullable();
            $table->string('file_name')->nullable();
            $table->unsignedBigInteger('file_size')->nullable();
            // SHA-256 of an uploaded file, and the ID in a Google link: both
            // used to spot the same file submitted twice.
            $table->char('hash', 64)->nullable()->index();
            $table->string('google_file_id')->nullable()->index();
            $table->timestamps();
        });

        $this->copyExistingAttachments();
    }

    /**
     * Reverse the migrations. The old columns still hold what was copied, so
     * documents saved before this migration keep their link or file.
     */
    public function down(): void
    {
        Schema::dropIfExists('attachments');
    }

    private function copyExistingAttachments(): void
    {
        $documents = DB::table('documents')
            ->select('id', 'document_type', 'document_type_other', 'google_workspace_link', 'file_path', 'file_name', 'submitted_at', 'created_at')
            ->orderBy('id')
            ->get()
            ->keyBy('id');

        foreach ($documents as $document) {
            $this->copy($document, $document, null, $document->submitted_at ?? $document->created_at);
        }

        $revisions = DB::table('document_revisions')
            ->select('id', 'document_id', 'google_workspace_link', 'file_path', 'file_name', 'created_at')
            ->orderBy('id')
            ->get();

        foreach ($revisions as $revision) {
            if ($document = $documents[$revision->document_id] ?? null) {
                $this->copy($revision, $document, $revision->id, $revision->created_at);
            }
        }
    }

    private function copy(object $submission, object $document, ?int $revisionId, ?string $at): void
    {
        $row = [
            'document_id' => $document->id,
            'revision_id' => $revisionId,
            'url' => null,
            'file_path' => null,
            'file_name' => null,
            'file_size' => null,
            'hash' => null,
            'google_file_id' => null,
            'created_at' => $at,
            'updated_at' => $at,
        ];

        if (filled($submission->google_workspace_link)) {
            DB::table('attachments')->insert([
                ...$row,
                'kind' => 'link',
                'url' => $submission->google_workspace_link,
                'google_file_id' => $this->googleFileId($submission->google_workspace_link),
            ]);
        } elseif (filled($submission->file_path)) {
            $path = $submission->file_path;
            $exists = Storage::exists($path);

            DB::table('attachments')->insert([
                ...$row,
                'kind' => 'file',
                'file_path' => $path,
                // Uploads saved before names were kept are named after the
                // document type, e.g. "Policy Draft.pdf".
                'file_name' => $submission->file_name ?? $this->typeLabel($document).'.'.pathinfo($path, PATHINFO_EXTENSION),
                'file_size' => $exists ? Storage::size($path) : null,
                'hash' => $exists ? $this->hash($path) : null,
            ]);
        }
    }

    private function googleFileId(string $url): ?string
    {
        return preg_match('#/d/([\w-]+)#', $url, $m) || preg_match('#[?&]id=([\w-]+)#', $url, $m)
            ? $m[1]
            : null;
    }

    private function hash(string $path): ?string
    {
        try {
            return hash_file('sha256', Storage::path($path)) ?: null;
        } catch (Throwable) {
            return null;
        }
    }

    private function typeLabel(object $document): string
    {
        return $document->document_type === 'Other' && filled($document->document_type_other)
            ? $document->document_type_other
            : $document->document_type;
    }
};
