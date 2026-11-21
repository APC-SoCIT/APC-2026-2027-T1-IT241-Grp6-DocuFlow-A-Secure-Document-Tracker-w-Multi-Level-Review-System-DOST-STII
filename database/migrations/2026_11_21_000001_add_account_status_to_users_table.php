<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // A disabled account can't log in and is left out of reviewer lists.
            $table->boolean('is_active')->default(true)->after('role');
            // Only for Super Admin accounts: "primary" or "backup".
            $table->string('super_admin_type')->nullable()->after('is_active');
        });

        // DocuFlow does not track sections.
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('section');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('section')->nullable()->after('role');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['is_active', 'super_admin_type']);
        });
    }
};
