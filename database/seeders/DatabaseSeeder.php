<?php

namespace Database\Seeders;

use App\Models\Document;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use RuntimeException;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        // Seeding never sends emails.
        config(['docuflow.send_emails' => false]);

        $this->call([
            RoleSeeder::class,
            DocumentTypeSeeder::class,
            WorkingDaySettingSeeder::class,
            AiSettingSeeder::class,
        ]);

        // Six accounts can have a real Google email address (config/docuflow.php);
        // every account gets the demo password. Keyed by email so re-running
        // the seeder is safe: an account still on its demo address moves to its
        // real one. Two Immediate Supervisors and two Section Heads, so an L1's or L2's own document can still go to
        // another reviewer (Self-Review Restriction). The Backup Super Admin
        // starts disabled.
        $accounts = [
            ['Raniel Dela Cruz', 'source@docuflow.test', Role::DOCUMENT_SOURCE, 'source_email'],
            ['Sofia Padua', 'l1@docuflow.test', Role::IMMEDIATE_SUPERVISOR, 'l1_email'],
            ['Carlo Baracena', 'l1b@docuflow.test', Role::IMMEDIATE_SUPERVISOR],
            ['Nairb Varona', 'l2@docuflow.test', Role::SECTION_HEAD, 'l2_email'],
            ['Beejay Carpio', 'l2b@docuflow.test', Role::SECTION_HEAD],
            ['RomeoJr Albeza', 'l3@docuflow.test', Role::DIVISION_CHIEF, 'l3_email'],
            ['Super Admin', 'superadmin@docuflow.test', Role::SUPER_ADMIN, 'super_admin_email', User::SUPER_ADMIN_PRIMARY],
            ['Backup Super Admin', 'backupadmin@docuflow.test', Role::SUPER_ADMIN, 'backup_admin_email', User::SUPER_ADMIN_BACKUP, User::STATUS_DISABLED],
        ];

        $emails = array_map(
            fn (array $account) => isset($account[3]) ? config("docuflow.{$account[3]}") : $account[1],
            $accounts,
        );
        if (count(array_unique($emails)) !== count($emails)) {
            throw new RuntimeException('Two seeded accounts have the same email address. Check the DOCUFLOW_*_EMAIL variables.');
        }

        $roles = Role::pluck('id', 'name');
        foreach ($accounts as $i => $account) {
            [$name, $demoEmail, $role, , $superAdminType, $status] = array_pad($account, 6, null);
            $user = User::whereRaw('lower(email) = ?', [$emails[$i]])->first()
                ?? User::where('email', $demoEmail)->first()
                ?? new User;
            $user->fill([
                'email' => $emails[$i],
                'full_name' => $name,
                'role_id' => $roles[$role],
                'super_admin_type' => $superAdminType,
                'status' => $status ?? User::STATUS_ACTIVE,
                'password' => config('docuflow.demo_password'),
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
