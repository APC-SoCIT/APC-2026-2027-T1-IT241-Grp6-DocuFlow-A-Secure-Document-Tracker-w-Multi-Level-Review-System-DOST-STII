<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('holidays', function (Blueprint $table) {
            $table->id();
            $table->foreignId('last_changed_by_id')->nullable()->constrained('users');
            $table->date('holiday_date')->unique();
            $table->string('name', 150);
            $table->enum('type', ['Holiday', 'Special Non-Working Day', 'Work Suspension']);
            $table->enum('source', ['Preloaded', 'Added']);
            $table->dateTime('updated_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('holidays');
    }
};
