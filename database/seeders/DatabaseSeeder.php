<?php

namespace Database\Seeders;

use App\Models\Document;
use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Accounts that existed under an older email. They are renamed in place
     * so their documents, reviews and notifications stay linked.
     */
    private const PREVIOUS_EMAILS = [
        'l1@docuflow.test' => 'l1.reyes@docuflow.test',
        'l1b@docuflow.test' => 'l1.cruz@docuflow.test',
        'l2b@docuflow.test' => 'l2.navarro@docuflow.test',
    ];

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        // Test accounts, all with password "password". Keyed by email so
        // re-running the seeder (e.g. on every Railway deploy) is safe.
        // Two L1s and two L2s, so an L1's or L2's own document can still go to
        // another reviewer (Self-Review Restriction). The Backup Super Admin
        // starts disabled.
        $accounts = [
            ['name' => 'Raniel Dela Cruz', 'email' => 'source@docuflow.test', 'role' => User::ROLE_DOCUMENT_SOURCE],
            ['name' => 'Sofia Padua', 'email' => 'l1@docuflow.test', 'role' => User::ROLE_L1],
            ['name' => 'Carlo Baracena', 'email' => 'l1b@docuflow.test', 'role' => User::ROLE_L1],
            ['name' => 'Nairb Varona', 'email' => 'l2@docuflow.test', 'role' => User::ROLE_L2],
            ['name' => 'Beejay Carpio', 'email' => 'l2b@docuflow.test', 'role' => User::ROLE_L2],
            ['name' => 'RomeoJr Albeza', 'email' => 'l3@docuflow.test', 'role' => User::ROLE_L3],
            ['name' => 'Primary Super Admin', 'email' => 'superadmin@docuflow.test', 'role' => User::ROLE_SUPER_ADMIN,
                'super_admin_type' => User::SUPER_ADMIN_PRIMARY],
            ['name' => 'Backup Super Admin', 'email' => 'backupadmin@docuflow.test', 'role' => User::ROLE_SUPER_ADMIN,
                'super_admin_type' => User::SUPER_ADMIN_BACKUP, 'is_active' => false],
        ];

        foreach ($accounts as $account) {
            $previousEmail = self::PREVIOUS_EMAILS[$account['email']] ?? null;
            if ($previousEmail && ! User::where('email', $account['email'])->exists()) {
                User::where('email', $previousEmail)->update(['email' => $account['email']]);
            }

            $user = User::updateOrCreate(
                ['email' => $account['email']],
                [
                    'name' => $account['name'],
                    'role' => $account['role'],
                    'password' => 'password',
                ],
            );

            // Not mass-assignable. The dashboard route requires a verified email.
            $user->forceFill([
                'email_verified_at' => now(),
                'is_active' => $account['is_active'] ?? true,
                'super_admin_type' => $account['super_admin_type'] ?? null,
            ])->save();
        }

        // Days that don't count toward TAT.
        $this->call(HolidaySeeder::class);

        // A fresh local database also gets the demo documents. Never on a
        // database that already has documents, and never outside local.
        if (app()->environment('local') && ! DemoSeeder::$running && Document::doesntExist()) {
            $this->call(DemoSeeder::class);
        }
    }
}
