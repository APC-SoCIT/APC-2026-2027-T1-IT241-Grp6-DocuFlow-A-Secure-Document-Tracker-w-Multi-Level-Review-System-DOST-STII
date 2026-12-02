<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('oic_periods', function (Blueprint $table) {
            $table->id();
            $table->foreignId('absent_reviewer_id')->constrained('users');
            $table->foreignId('oic_id')->constrained('users');
            $table->string('reason', 500);
            $table->date('start_date');
            $table->date('end_date')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('oic_periods');
    }
};
