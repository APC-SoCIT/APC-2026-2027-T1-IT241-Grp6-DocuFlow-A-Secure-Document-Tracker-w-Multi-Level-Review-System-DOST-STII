<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('review_assignment_id')->unique()->constrained('review_assignments');
            $table->enum('decision', ['Forwarded', 'Endorsed', 'Approved', 'Returned']);
            $table->text('official_remarks');
            $table->boolean('marked_for_ai')->default(false);
            $table->dateTime('decided_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reviews');
    }
};
