<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

/**
 * The seeded accounts' email addresses and password come from the settings.
 */
class SeederAccountsTest extends TestCase
{
    use RefreshDatabase;

    private const EMAILS = [
        'source' => 'Raniel Dela Cruz',
        'l1' => 'Sofia Padua',
        'l2' => 'Nairb Varona',
        'l3' => 'RomeoJr Albeza',
        'super_admin' => 'Super Admin',
        'backup_admin' => 'Backup Super Admin',
    ];

    private function useOtherEmails(): void
    {
        foreach (array_keys(self::EMAILS) as $key) {
            config(["docuflow.{$key}_email" => "{$key}@example.com"]);
        }
        config(['docuflow.demo_password' => 'a-strong-one']);
    }

    private function assertOtherEmails(): void
    {
        foreach (self::EMAILS as $key => $name) {
            $this->assertSame($name, User::where('email', "{$key}@example.com")->sole()->full_name);
        }
        foreach (User::all() as $user) {
            $this->assertTrue(Hash::check('a-strong-one', $user->password), $user->email);
        }
        $this->assertSame(1, User::active()->withRole(Role::DIVISION_CHIEF)->count());
    }

    public function test_the_accounts_get_the_emails_and_password_in_the_settings(): void
    {
        $this->useOtherEmails();
        $this->seed();

        $this->assertOtherEmails();
        $this->assertSame(8, User::count());
    }

    public function test_seeding_again_moves_the_demo_accounts_to_their_new_emails(): void
    {
        $this->seed();
        $ids = User::orderBy('id')->pluck('id')->all();

        $this->useOtherEmails();
        $this->seed();
        $this->seed();

        $this->assertOtherEmails();
        $this->assertSame($ids, User::orderBy('id')->pluck('id')->all());
    }

    public function test_the_demo_data_uses_the_emails_in_the_settings(): void
    {
        Storage::fake();
        $this->useOtherEmails();

        $this->seed(DemoSeeder::class);

        $this->assertOtherEmails();
        $this->assertGreaterThan(0, User::where('email', 'source@example.com')->sole()->submittedDocuments()->count());
    }

    public function test_the_demo_addresses_still_log_in_to_the_same_accounts(): void
    {
        $this->useOtherEmails();
        $this->seed();
        $addresses = ['source@docuflow.test' => 'source', 'L1@docuflow.test' => 'l1', 'l2@docuflow.test' => 'l2', 'l3@docuflow.test' => 'l3', 'superadmin@docuflow.test' => 'super_admin'];

        foreach ($addresses as $address => $key) {
            $this->post(route('login'), ['email' => $address, 'password' => 'wrong'])->assertSessionHasErrors('email');
            $this->assertGuest();
            $this->post(route('login'), ['email' => $address, 'password' => 'a-strong-one'])->assertSessionHasNoErrors();
            $this->assertAuthenticatedAs(User::where('email', "{$key}@example.com")->sole());
            $this->post(route('logout'));
        }

        // The Backup Super Admin is disabled, whichever address is used.
        $this->post(route('login'), ['email' => 'backupadmin@docuflow.test', 'password' => 'a-strong-one'])
            ->assertSessionHasErrors(['email' => 'Your account is disabled. Please contact DOST-STII IT.']);

        // Not while the demo login is off.
        config(['docuflow.demo_login' => false]);
        $this->post(route('login'), ['email' => 'l1@docuflow.test', 'password' => 'a-strong-one'])->assertNotFound();
        $this->assertGuest();
    }

    public function test_two_accounts_with_the_same_email_are_refused(): void
    {
        config(['docuflow.l1_email' => 'same@example.com', 'docuflow.super_admin_email' => 'same@example.com']);

        $this->expectException(RuntimeException::class);
        $this->seed();
    }
}
