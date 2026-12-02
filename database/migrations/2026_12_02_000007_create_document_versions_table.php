<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('document_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('document_id')->constrained('documents');
            $table->unsignedSmallInteger('version_number')->default(1);
            $table->unsignedSmallInteger('attempt_number')->default(1);
            $table->text('change_note')->nullable();
            $table->boolean('unchanged_warning')->default(false);
            $table->dateTime('submitted_at');
            $table->dateTime('replaced_at')->nullable();

            // Named by hand: the generated name is longer than MySQL allows.
            $table->unique(['document_id', 'version_number', 'attempt_number'], 'document_versions_version_attempt_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('document_versions');
    }
};
