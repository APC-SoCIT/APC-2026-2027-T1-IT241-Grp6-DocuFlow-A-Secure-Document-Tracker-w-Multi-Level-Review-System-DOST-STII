<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('working_day_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('changed_by_id')->nullable()->constrained('users');
            $table->date('effective_from');
            $table->boolean('monday')->default(true);
            $table->boolean('tuesday')->default(true);
            $table->boolean('wednesday')->default(true);
            $table->boolean('thursday')->default(true);
            $table->boolean('friday')->default(false);
            $table->boolean('saturday')->default(false);
            $table->boolean('sunday')->default(false);
            $table->dateTime('changed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('working_day_settings');
    }
};
