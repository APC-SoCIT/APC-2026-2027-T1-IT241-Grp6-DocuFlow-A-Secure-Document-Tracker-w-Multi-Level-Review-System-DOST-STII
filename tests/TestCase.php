<?php

namespace Tests;

use App\Models\Attachment;
use App\Models\Document;
use App\Models\DocumentVersion;
use App\Models\Review;
use App\Models\ReviewAssignment;
use App\Services\GoogleDriveService;
use App\Services\LinkCheck;
use Database\Seeders\DocumentTypeSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\WorkingDaySettingSeeder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;

abstract class TestCase extends BaseTestCase
{
    /**
     * No test may reach the internet. Every link is readable in Google Drive
     * (without a content hash), except where a test says otherwise.
     */
    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        $this->app->instance(GoogleDriveService::class, new class extends GoogleDriveService
        {
            public function check(string $url): LinkCheck
            {
                return new LinkCheck(Attachment::CHECK_CHECKED);
            }
        });
    }

    /**
     * Every test database starts with the roles, the document types and
     * the working days, as a real install does.
     */
    protected function setUpTraits()
    {
        $uses = parent::setUpTraits();

        if (isset($uses[RefreshDatabase::class])) {
            $this->seed([RoleSeeder::class, DocumentTypeSeeder::class, WorkingDaySettingSeeder::class]);
        }

        return $uses;
    }

    /**
     * After every test with a database: a document in review has exactly
     * one open review assignment; every other document has none (Rule 42).
     */
    protected function tearDown(): void
    {
        try {
            if ($this->app && isset(class_uses_recursive(static::class)[RefreshDatabase::class]) && $this->status()->isSuccess()) {
                $this->assertOpenAssignmentRule();
            }
        } finally {
            parent::tearDown();
        }
    }

    protected function assertOpenAssignmentRule(): void
    {
        foreach (Document::all() as $document) {
            $open = ReviewAssignment::whereIn('document_version_id', DocumentVersion::where('document_id', $document->id)->select('id'))
                ->whereNull('ended_at')
                ->count();
            $expected = in_array($document->status, Document::PENDING_BY_LEVEL, true) ? 1 : 0;

            $this->assertSame($expected, $open, "{$document->reference_number} ({$document->status}) has {$open} open review assignments.");
        }
    }

    /**
     * Every decision on a document, oldest first.
     */
    protected function reviewsOf(Document $document): Builder
    {
        return Review::query()
            ->whereHas('assignment.version', fn (Builder $v) => $v->where('document_id', $document->id))
            ->orderBy('id');
    }
}
