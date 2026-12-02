<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * With the demo data, every page each account can reach opens without an error.
 */
class EveryPageOpensTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_page_opens_for_every_role(): void
    {
        Storage::fake();
        $this->seed(DemoSeeder::class);

        $accounts = ['source', 'l1', 'l1b', 'l2', 'l2b', 'l3', 'superadmin', 'lorna'];
        foreach ($accounts as $name) {
            $user = User::where('email', "{$name}@docuflow.test")->firstOrFail();

            foreach ([...$user->navigation(), 'notifications.index', 'profile'] as $page) {
                $this->actingAs($user)->get(route($page))->assertOk();
            }
            $this->actingAs($user)->getJson(route('documents.search'))->assertOk();
            $this->actingAs($user)->getJson(route('notifications.recent'))->assertOk();

            // Every document this account can see opens (a cancelled one of
            // their own opens its correction form instead).
            foreach (Document::visibleTo($user)->get() as $document) {
                $response = $this->actingAs($user)->get(route('documents.show', $document));
                $document->status === Document::STATUS_CANCELLED && $document->submitter_id === $user->id
                    ? $response->assertRedirect(route('documents.cancelled.edit', $document))
                    : $response->assertOk();
            }
        }

        // The submitter's correction and resubmission forms.
        $source = User::where('email', 'source@docuflow.test')->firstOrFail();
        $cancelled = Document::where('status', Document::STATUS_CANCELLED)->sole();
        $this->actingAs($source)->get(route('documents.cancelled.edit', $cancelled))->assertOk();
        foreach (Document::where('status', Document::STATUS_RETURNED)->get() as $returned) {
            $this->actingAs($source)->get(route('documents.resubmit.edit', $returned))->assertOk();
        }
    }
}
