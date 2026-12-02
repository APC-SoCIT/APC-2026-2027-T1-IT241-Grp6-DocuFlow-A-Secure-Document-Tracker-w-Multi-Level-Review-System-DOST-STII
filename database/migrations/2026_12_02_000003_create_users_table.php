<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->foreignId('role_id')->constrained('roles');
            $table->string('email', 255)->unique();
            $table->string('full_name', 150);
            $table->string('profile_photo_url', 2048)->nullable();
            $table->enum('status', ['Active', 'Disabled'])->default('Active');
            $table->enum('super_admin_type', ['Primary', 'Backup'])->nullable();
            $table->dateTime('last_login_at')->nullable();
            $table->dateTime('created_at')->useCurrent();
            $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();

            // Not business data: only for email and password login until
            // Sign in with Google is added.
            $table->string('password')->nullable();
            $table->rememberToken();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('users');
    }
};
