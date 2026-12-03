<?php

namespace Tests\Feature;

use App\Models\AiFeedback;
use App\Models\AiSetting;
use App\Models\Attachment;
use App\Models\AuditLog;
use App\Models\Document;
use App\Models\User;
use App\Services\GoogleDriveService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * The Google Drive check of submitted links, with Google's answers faked.
 */
class GoogleDriveTest extends TestCase
{
    use RefreshDatabase;

    private const ACCOUNT = 'reader@project.example.com';

    private const PDF = 'application/pdf';

    private const DOC = 'application/vnd.google-apps.document';

    private const SHEET = 'application/vnd.google-apps.spreadsheet';

    private const SLIDES = 'application/vnd.google-apps.presentation';

    private const DOCX = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';

    private User $source;

    private User $l1;

    /** @var array<string, mixed> What Google has: file ID => [type, content, size] or a faked response. */
    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed();
        Storage::fake();

        $this->source = User::where('email', 'source@docuflow.test')->firstOrFail();
        $this->l1 = User::where('email', 'l1@docuflow.test')->firstOrFail();

        $this->app->forgetInstance(GoogleDriveService::class);
        $this->useKey('not a real key');
        Http::fake(fn (Request $request) => $this->answer($request));
    }

    private function useKey(string $privateKey): void
    {
        $key = base64_encode(json_encode(['client_email' => self::ACCOUNT, 'private_key' => $privateKey]));
        config(['docuflow.google_service_account_json' => $key]);
        Cache::put('google_drive_token:'.hash('sha256', $key), 'a-token', 60);
    }

    private function answer(Request $request)
    {
        if (! str_starts_with($request->url(), 'https://www.googleapis.com/drive/v3/files/')) {
            return Http::response(['access_token' => 'a-new-token', 'expires_in' => 3600]);
        }

        $path = substr((string) parse_url($request->url(), PHP_URL_PATH), strlen('/drive/v3/files/'));
        [$id, $export] = array_pad(explode('/', $path), 2, null);
        $file = $this->files[$id] ?? Http::response(['error' => ['errors' => [['reason' => 'notFound']]]], 404);
        if (! is_array($file)) {
            return $file instanceof \Closure ? $file($request) : $file;
        }

        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
        [$type, $content, $size] = [...$file, null, null];
        $isContent = $export === 'export' || ($query['alt'] ?? null) === 'media';
        if ($isContent) {
            return $content === null ? Http::response('', 403) : Http::response($content);
        }

        return Http::response(['id' => $id, 'name' => "Title of {$id}", 'mimeType' => $type] + ($size ? ['size' => (string) $size] : []));
    }

    private function doc(string $id): string
    {
        return "https://docs.google.com/document/d/{$id}/edit";
    }

    private function drive(string $id): string
    {
        return "https://drive.google.com/file/d/{$id}/view";
    }

    private function submit(array $links, array $data = []): TestResponse
    {
        return $this->actingAs($this->source)->post(route('documents.store'), [
            'document_type' => 'Memo',
            'source_type' => 'link',
            'links' => $links,
            'first_reviewer_id' => $this->l1->id,
            ...$data,
        ]);
    }

    private function latest(): Document
    {
        return Document::latest('id')->firstOrFail();
    }

    private function returned(Document $document): Document
    {
        $this->actingAs($this->l1)->post(route('reviews.store', $document), ['action' => 'return', 'remarks' => 'Fix it.'])->assertSessionHasNoErrors();

        return $document->fresh();
    }

    private function attachment(): Attachment
    {
        return $this->latest()->currentVersion->attachments()->sole();
    }

    private function check(string $url)
    {
        return app(GoogleDriveService::class)->check($url);
    }

    public function test_a_shared_doc_is_checked_and_its_title_and_hash_are_saved(): void
    {
        $this->files['doc1'] = [self::DOC, "\xEF\xBB\xBFLine 1\r\nLine 2\r\n"];

        $this->submit([$this->doc('doc1')])->assertSessionHasNoErrors()->assertSessionMissing('submissionWarning');

        $attachment = $this->attachment();
        $this->assertSame(
            [Attachment::CHECK_CHECKED, hash('sha256', "Line 1\nLine 2"), self::DOC, 'Title of doc1'],
            [$attachment->check_result, $attachment->content_hash, $attachment->mime_type, $attachment->file_name],
        );
        Http::assertSent(fn (Request $r) => $r->hasHeader('Authorization', 'Bearer a-token') && str_contains($r->url(), 'doc1/export') && str_contains($r->url(), 'text%2Fplain'));

        // The title is shown, in place of "Google Docs".
        $this->actingAs($this->l1)->get(route('documents.show', $this->latest()))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('originalAttachments.0.name', 'Title of doc1')
                ->where('originalAttachments.0.not_shared', false)
                ->where('review.linkChecks', ['notShared' => 0, 'unreachable' => 0]));
    }

    public function test_the_same_doc_or_the_same_content_in_another_document_is_a_duplicate(): void
    {
        $this->files['doc1'] = [self::DOC, 'Same words'];
        $this->files['copy'] = [self::DOC, "Same words\n"];
        $this->files['empty1'] = [self::SLIDES, ' '];
        $this->files['empty2'] = [self::SLIDES, ''];
        $this->submit([$this->doc('doc1')]);
        $first = $this->latest();
        $warning = ['kind' => 'duplicate', 'reference_number' => $first->reference_number];

        $this->submit([$this->doc('doc1')])->assertSessionHas('submissionWarning', $warning);
        $this->submit([$this->doc('copy')])->assertSessionHas('submissionWarning', $warning);
        $this->submit([$this->doc('copy')], ['confirm_duplicate' => 1])->assertSessionHasNoErrors();
        $this->assertSame($first->reference_number, $this->attachment()->duplicate_reference);

        // Files with no text are not the same file.
        $this->submit(['https://docs.google.com/presentation/d/empty1/edit'])->assertSessionMissing('submissionWarning');
        $this->submit(['https://docs.google.com/presentation/d/empty2/edit'])->assertSessionMissing('submissionWarning');
        $this->assertSame([Attachment::CHECK_CHECKED, null], [$this->attachment()->check_result, $this->attachment()->content_hash]);
        $this->submit(['https://docs.google.com/presentation/d/empty2/edit'])->assertSessionHas('submissionWarning');
    }

    public function test_a_drive_pdf_and_the_same_uploaded_pdf_are_duplicates(): void
    {
        $pdf = '%PDF-1.4 the report';
        $this->files['pdf1'] = [self::PDF, $pdf, strlen($pdf)];
        $upload = fn () => UploadedFile::fake()->createWithContent('report.pdf', $pdf);
        $asFile = fn (array $data = []) => $this->submit([], ['source_type' => 'file', 'links' => null, 'files' => [$upload()], ...$data]);

        $this->submit([$this->drive('pdf1')])->assertSessionHasNoErrors();
        $this->assertSame([Attachment::CHECK_CHECKED, hash('sha256', $pdf)], [$this->attachment()->check_result, $this->attachment()->content_hash]);
        $reference = $this->latest()->reference_number;

        $asFile()->assertSessionHas('submissionWarning', ['kind' => 'duplicate', 'reference_number' => $reference]);
        $asFile(['confirm_duplicate' => 1])->assertSessionHasNoErrors();
        $this->submit(['https://drive.google.com/open?id=pdf1'])->assertSessionHas('submissionWarning', ['kind' => 'duplicate', 'reference_number' => $reference]);
        $this->assertSame(2, Document::count());
    }

    public function test_the_wrong_type_or_size_is_blocked(): void
    {
        $this->files['mp4'] = ['video/mp4', 'x', 10];
        $this->files['pptx'] = ['application/vnd.openxmlformats-officedocument.presentationml.presentation', 'x', 10];
        $this->files['folder'] = ['application/vnd.google-apps.folder'];
        $this->files['big'] = [self::PDF, 'x', 12 * 1024 * 1024];
        $this->files['exact'] = [self::PDF, 'x', 10 * 1024 * 1024];
        $type = 'Only PDF, Word (DOCX), and Excel (XLSX) files can be linked from Google Drive.';

        foreach (['mp4', 'pptx', 'folder'] as $id) {
            $this->submit([$this->drive($id)], ['confirm_link_check' => 1])->assertSessionHasErrors(['links.0' => $type]);
        }
        // A Word file opened in Google Docs, or anything else behind a Docs address, follows the same rules.
        $this->submit([$this->doc('pptx')], ['confirm_link_check' => 1])->assertSessionHasErrors(['links.0' => $type]);
        $this->submit([$this->drive('exact'), $this->drive('big')])
            ->assertSessionHasErrors(['links.1' => 'Files linked from Google Drive must be 10MB or smaller, like uploaded files.'])
            ->assertSessionDoesntHaveErrors('links.0');
        $this->assertSame(0, Document::count());

        $this->submit([$this->drive('exact')])->assertSessionHasNoErrors();
        $this->assertSame(1, Document::count());
    }

    public function test_the_address_that_is_checked_is_the_one_that_is_shown(): void
    {
        $this->assertSame('good', Attachment::googleFileIdFrom('https://drive.google.com/open?id=good&x=/d/other'));
        $this->assertSame('good', Attachment::googleFileIdFrom('https://drive.google.com/open?id=good#&id=other'));
        $this->assertSame('https://drive.google.com/file/d/good/preview', (new Attachment(['link_url' => 'https://drive.google.com/open?id=good#&id=other']))->googlePreviewUrl());
        $this->assertSame('https://drive.google.com/file/d/good/preview', (new Attachment(['link_url' => $this->drive('good')]))->googlePreviewUrl());
    }

    public function test_a_doc_that_is_not_shared_warns_and_can_be_continued(): void
    {
        $this->files['shared'] = [self::DOC, 'Words'];
        $links = [$this->doc('private'), $this->doc('shared')];

        $this->submit($links)
            ->assertRedirect(route('documents.create'))
            ->assertSessionHas('submissionWarning', ['kind' => 'links', 'not_shared' => [$links[0]], 'unreachable' => [], 'account' => self::ACCOUNT]);
        $this->assertSame(0, Document::count());

        $this->submit($links, ['confirm_link_check' => 1])->assertSessionHasNoErrors()->assertSessionMissing('submissionWarning');
        $document = $this->latest();
        $this->assertSame([Attachment::CHECK_NOT_SHARED, Attachment::CHECK_CHECKED], $document->currentVersion->attachments()->orderBy('id')->pluck('check_result')->all());
        $this->assertSame(1, AuditLog::where('action', AuditLog::DOCUMENT_SUBMITTED)->sole()->new_values['files_not_checked_for_duplicates']);

        $this->actingAs($this->l1)->get(route('documents.show', $document))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('review.linkChecks', ['notShared' => 1, 'unreachable' => 0])
                ->where('originalAttachments.0.not_shared', true));

        // That file gets no duplicate check.
        $this->submit([$this->doc('private')], ['confirm_link_check' => 1])->assertSessionMissing('submissionWarning');
        $this->assertSame(2, Document::count());
    }

    public function test_both_warnings_show_one_after_the_other(): void
    {
        $this->files['shared'] = [self::DOC, 'Words'];
        $this->submit([$this->doc('shared')]);
        $links = [$this->doc('private'), $this->doc('shared')];

        $this->submit($links)->assertSessionHas('submissionWarning.kind', 'links');
        $this->submit($links, ['confirm_link_check' => 1])->assertSessionHas('submissionWarning.kind', 'duplicate');
        $this->assertSame(1, Document::count());
        $this->submit($links, ['confirm_link_check' => 1, 'confirm_duplicate' => 1])->assertSessionMissing('submissionWarning');
        $this->assertSame(2, Document::count());
    }

    public function test_a_drive_file_that_is_not_shared_cannot_be_submitted(): void
    {
        $message = 'Share this Drive file with '.self::ACCOUNT.' as Viewer so DocuFlow can check its file type, or upload the file instead.';

        $this->submit([$this->drive('private')], ['confirm_link_check' => 1])->assertSessionHasErrors(['links.0' => $message]);
        $this->assertSame(0, Document::count());
    }

    public function test_google_being_down_warns_for_docs_and_blocks_drive_files(): void
    {
        $down = [
            fn () => Http::response('', 503),
            fn () => Http::response('', 429),
            fn () => throw new ConnectionException('Timed out'),
            fn () => Http::response(['error' => ['errors' => [['reason' => 'userRateLimitExceeded']]]], 403),
            fn () => Http::response(['error' => ['errors' => [['reason' => 'accessNotConfigured']]]], 403),
            fn () => Http::response('', 401),
            fn () => Http::response('not json'),
        ];
        foreach ($down as $answer) {
            $this->useKey('not a real key');
            $this->files['x'] = $answer;
            $this->assertSame(Attachment::CHECK_GOOGLE_UNREACHABLE, $this->check($this->doc('x'))->result);
        }

        $this->useKey('not a real key');
        $this->files['x'] = fn () => Http::response('', 503);
        $this->submit([$this->doc('x')])->assertSessionHas('submissionWarning', ['kind' => 'links', 'not_shared' => [], 'unreachable' => [$this->doc('x')], 'account' => self::ACCOUNT]);
        $this->submit([$this->drive('x')], ['confirm_link_check' => 1])
            ->assertSessionHasErrors(['links.0' => "DocuFlow couldn't reach Google Drive to check this file. Try again later, or upload the file instead."]);
        $this->assertSame(0, Document::count());

        $this->submit([$this->doc('x')], ['confirm_link_check' => 1])->assertSessionHasNoErrors();
        $this->assertSame(Attachment::CHECK_GOOGLE_UNREACHABLE, $this->attachment()->check_result);
        $this->actingAs($this->l1)->get(route('documents.show', $this->latest()))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('review.linkChecks', ['notShared' => 0, 'unreachable' => 1]));
    }

    public function test_the_rest_is_not_waited_for_when_google_is_down(): void
    {
        $this->files['x'] = fn () => Http::response('', 503);

        $checks = app(GoogleDriveService::class)->checkAll([2 => $this->doc('x'), 4 => $this->doc('y'), 5 => $this->doc('z')]);

        $this->assertSame([2, 4, 5], array_keys($checks));
        $this->assertSame([Attachment::CHECK_GOOGLE_UNREACHABLE], array_values(array_unique(array_column($checks, 'result'))));
        Http::assertSentCount(1);
    }

    public function test_without_a_key_google_counts_as_unreachable(): void
    {
        foreach ([null, '', 'not base64 %%', base64_encode('not json'), base64_encode('{"client_email":"a"}')] as $key) {
            config(['docuflow.google_service_account_json' => $key]);
            $this->assertSame(Attachment::CHECK_GOOGLE_UNREACHABLE, $this->check($this->doc('doc1'))->result);
        }
        Http::assertNothingSent();

        // The account on the form: the setting, else the key's own.
        $this->useKey('not a real key');
        $this->assertSame(self::ACCOUNT, app(GoogleDriveService::class)->accountEmail());
        config(['docuflow.google_account_email' => 'set@example.com']);
        $this->actingAs($this->source)->get(route('documents.create'))->assertInertia(fn (AssertableInertia $page) => $page->where('googleAccountEmail', 'set@example.com'));
    }

    public function test_a_key_that_does_not_work_counts_as_unreachable(): void
    {
        Cache::flush();

        $this->assertSame(Attachment::CHECK_GOOGLE_UNREACHABLE, $this->check($this->doc('doc1'))->result);
    }

    public function test_the_access_token_is_asked_for_once(): void
    {
        // A throwaway key. PHP on Windows needs to be given an OpenSSL config file.
        $config = tempnam(sys_get_temp_dir(), 'ssl');
        file_put_contents($config, '[req]
distinguished_name = dn
[dn]
');
        $options = ['config' => $config, 'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA];
        openssl_pkey_export(openssl_pkey_new($options), $pem, null, $options);
        unlink($config);
        $this->useKey($pem);
        Cache::flush();
        $this->files['doc1'] = [self::DOC, 'Words'];

        $this->assertSame(Attachment::CHECK_CHECKED, $this->check($this->doc('doc1'))->result);
        $this->check($this->doc('doc1'));

        Http::assertSent(fn (Request $r) => $r->hasHeader('Authorization', 'Bearer a-new-token'));
        $this->assertCount(1, Http::recorded(fn (Request $r) => str_contains($r->url(), 'oauth2')));
    }

    public function test_content_that_cannot_be_read_is_unreadable_but_accepted(): void
    {
        $this->files['doc1'] = [self::DOC];
        $this->files['docx'] = [self::DOCX, null, 10];
        $this->files['sheet'] = [self::SHEET, 'a,b'];

        $this->submit([$this->doc('doc1'), $this->drive('docx'), 'https://docs.google.com/spreadsheets/d/sheet/edit'])
            ->assertSessionHasNoErrors()->assertSessionMissing('submissionWarning');

        $this->assertSame(
            [[Attachment::CHECK_UNREADABLE, null], [Attachment::CHECK_UNREADABLE, null], [Attachment::CHECK_CHECKED, hash('sha256', 'a,b')]],
            $this->latest()->currentVersion->attachments()->orderBy('id')->get()->map(fn (Attachment $a) => [$a->check_result, $a->content_hash])->all(),
        );
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'sheet/export') && str_contains($r->url(), 'text%2Fcsv'));
    }

    public function test_an_edited_doc_is_a_change_and_an_unedited_one_is_not(): void
    {
        $this->files['doc1'] = [self::DOC, 'First words'];
        $this->submit([$this->doc('doc1')]);
        $document = $this->returned($this->latest());
        $resubmit = fn () => $this->actingAs($this->source)->post(route('documents.resubmit', $document), [
            'change_note' => 'Fixed.', 'source_type' => 'link', 'links' => [$this->doc('doc1')],
        ]);

        $resubmit()->assertSessionHas('submissionWarning', ['kind' => 'unchanged']);

        $this->files['doc1'] = [self::DOC, 'Better words'];
        $resubmit()->assertSessionHasNoErrors()->assertSessionMissing('submissionWarning');
        $this->assertSame(1, $document->fresh()->revision_count);
    }

    public function test_a_resubmitted_or_corrected_document_is_checked_too(): void
    {
        $this->files['doc1'] = [self::DOC, 'Words'];
        $this->submit([$this->doc('doc1')]);
        $document = $this->latest();

        // A cancelled submission, corrected.
        $this->actingAs($this->source)->post(route('documents.cancel', $document), ['reason' => 'Wrong link'])->assertSessionHasNoErrors();
        $correct = fn (array $data = []) => $this->actingAs($this->source)->post(route('documents.cancelled.update', $document), [
            'document_type' => 'Memo', 'source_type' => 'link', 'links' => [$this->doc('private')], 'first_reviewer_id' => $this->l1->id, ...$data,
        ]);
        $correct()->assertRedirect(route('documents.cancelled.edit', $document))->assertSessionHas('submissionWarning.kind', 'links');
        $correct(['confirm_link_check' => 1])->assertSessionHasNoErrors();
        $this->assertSame(Attachment::CHECK_NOT_SHARED, $this->attachment()->check_result);

        // A resubmission, and a cancelled resubmission, corrected.
        $document = $this->returned($document->fresh());
        $resubmit = fn (array $data = []) => $this->actingAs($this->source)->post(route('documents.resubmit', $document), [
            'change_note' => 'Fixed.', 'source_type' => 'link', 'links' => [$this->doc('other')], ...$data,
        ]);
        $resubmit()->assertRedirect(route('documents.resubmit.edit', $document))->assertSessionHas('submissionWarning.kind', 'links');
        $resubmit(['confirm_link_check' => 1])->assertSessionHasNoErrors();
        $this->assertSame(1, $document->fresh()->revision_count);

        $this->actingAs($this->source)->post(route('documents.cancel', $document), ['reason' => 'Wrong link'])->assertSessionHasNoErrors();
        $correct(['change_note' => 'Fixed.', 'links' => [$this->drive('private')]])->assertSessionHasErrors('links.0');
        $correct(['change_note' => 'Fixed.', 'links' => [$this->doc('doc1')]])->assertSessionHasNoErrors();
        $this->assertSame(Document::STATUS_PENDING_L1, $document->fresh()->status);
    }

    public function test_without_a_readable_file_the_ai_feedback_says_so(): void
    {
        AiSetting::sole()->update(['is_enabled' => true]);
        $this->files['doc1'] = [self::DOC, 'Words'];
        $statuses = fn () => $this->latest()->currentVersion->aiFeedback()->pluck('status')->unique()->values()->all();

        $this->submit([$this->doc('private')], ['confirm_link_check' => 1]);
        $this->assertSame([AiFeedback::STATUS_NO_READABLE_FILE], $statuses());

        $this->submit([$this->doc('private'), $this->doc('doc1')], ['confirm_link_check' => 1]);
        $this->assertSame([AiFeedback::STATUS_AI_UNAVAILABLE], $statuses());

        AiSetting::sole()->update(['is_enabled' => false]);
        $this->submit([$this->doc('private')], ['confirm_link_check' => 1]);
        $this->assertSame([AiFeedback::STATUS_AI_OFF], $statuses());
    }
}
