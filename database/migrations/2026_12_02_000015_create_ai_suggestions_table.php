<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_suggestions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ai_feedback_id')->constrained('ai_feedback');
            $table->foreignId('review_id')->nullable()->constrained('reviews');
            $table->text('suggestion_text');
            $table->enum('response', ['Accept', 'Modify', 'Disregard', 'Flag'])->nullable();
            $table->text('modified_text')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_suggestions');
    }
};
