<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attachments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('document_version_id')->constrained('document_versions');
            $table->enum('kind', ['Link', 'File']);
            $table->string('link_url', 2048)->nullable();
            $table->string('file_path', 500)->nullable();
            $table->string('file_name', 255)->nullable();
            $table->string('mime_type', 150)->nullable();
            $table->unsignedInteger('size_bytes')->nullable();
            $table->char('content_hash', 64)->nullable();
            $table->enum('check_result', ['Checked', 'Not shared', 'Unreadable', 'Google unreachable']);
            $table->string('duplicate_reference', 30)->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attachments');
    }
};
