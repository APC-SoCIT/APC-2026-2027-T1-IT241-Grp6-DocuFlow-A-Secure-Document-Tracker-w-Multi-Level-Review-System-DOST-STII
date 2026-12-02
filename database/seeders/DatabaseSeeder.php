<?php

namespace Database\Seeders;

use App\Models\Document;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $this->call([
            RoleSeeder::class,
            DocumentTypeSeeder::class,
            WorkingDaySettingSeeder::class,
            AiSettingSeeder::class,
        ]);

        // Demo accounts, all with password "password". Keyed by email so
        // re-running the seeder is safe. Two Immediate Supervisors and two
        // Section Heads, so an L1's or L2's own document can still go to
        // another reviewer (Self-Review Restriction). The Backup Super Admin
        // starts disabled.
        $accounts = [
            ['Raniel Dela Cruz', 'source@docuflow.test', Role::DOCUMENT_SOURCE],
            ['Sofia Padua', 'l1@docuflow.test', Role::IMMEDIATE_SUPERVISOR],
            ['Carlo Baracena', 'l1b@docuflow.test', Role::IMMEDIATE_SUPERVISOR],
            ['Nairb Varona', 'l2@docuflow.test', Role::SECTION_HEAD],
            ['Beejay Carpio', 'l2b@docuflow.test', Role::SECTION_HEAD],
            ['RomeoJr Albeza', 'l3@docuflow.test', Role::DIVISION_CHIEF],
            ['Primary Super Admin', 'superadmin@docuflow.test', Role::SUPER_ADMIN, User::SUPER_ADMIN_PRIMARY],
            ['Backup Super Admin', 'backupadmin@docuflow.test', Role::SUPER_ADMIN, User::SUPER_ADMIN_BACKUP, User::STATUS_DISABLED],
        ];

        $roles = Role::pluck('id', 'name');
        foreach ($accounts as $account) {
            [$name, $email, $role, $superAdminType, $status] = array_pad($account, 5, null);
            User::updateOrCreate(['email' => $email], [
                'full_name' => $name,
                'role_id' => $roles[$role],
                'super_admin_type' => $superAdminType,
                'status' => $status ?? User::STATUS_ACTIVE,
                'password' => 'password',
            ]);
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
