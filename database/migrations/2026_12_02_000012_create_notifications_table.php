<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('receiver_id')->constrained('users');
            $table->foreignId('document_id')->nullable()->constrained('documents');
            $table->enum('type', [
                'New assignment',
                'Progress',
                'Approved',
                'Returned',
                'Return notice',
                'Changes completed',
                'Overdue',
                'Moved',
                'Returned by system',
                'Role changed',
                'Account disabled',
                'Account reactivated',
            ]);
            $table->text('message');
            $table->enum('channel', ['Both', 'In-system only', 'Email only']);
            $table->enum('email_status', ['Not needed', 'Pending', 'Sent', 'Failed']);
            $table->dateTime('read_at')->nullable();
            $table->dateTime('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notifications');
    }
};
