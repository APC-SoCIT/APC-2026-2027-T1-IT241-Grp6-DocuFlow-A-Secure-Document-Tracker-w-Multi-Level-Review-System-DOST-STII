<?php

namespace App\Mail;

use App\Models\Notification;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * The email of one notification: its message and a button to open it in
 * DocuFlow. Never any attachments, file links or Google Workspace links.
 */
class NotificationMail extends Mailable
{
    public function __construct(public Notification $notification) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->subjectLine());
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'mail.notification',
            text: 'mail.notification-text',
            with: [
                'name' => $this->notification->receiver->full_name,
                'body' => $this->notification->message,
                'url' => $this->url(),
            ],
        );
    }

    private function subjectLine(): string
    {
        $ref = $this->notification->document?->reference_number;

        return match ($this->notification->type) {
            Notification::TYPE_NEW_ASSIGNMENT => 'DocuFlow: New document for your review'.($ref ? " – {$ref}" : ''),
            Notification::TYPE_RETURNED => "DocuFlow: {$ref} was returned to you",
            Notification::TYPE_RETURNED_BY_SYSTEM => "DocuFlow: {$ref} was returned by the system",
            Notification::TYPE_OVERDUE => "DocuFlow: {$ref} is overdue for review",
            Notification::TYPE_ACCOUNT_DISABLED => 'DocuFlow: Your account was disabled',
            Notification::TYPE_ACCOUNT_REACTIVATED => 'DocuFlow: Your account was reactivated',
            default => 'DocuFlow',
        };
    }

    /**
     * Where the button goes; null for no button.
     */
    private function url(): ?string
    {
        return match (true) {
            $this->notification->type === Notification::TYPE_ACCOUNT_DISABLED => null,
            $this->notification->document !== null => route('documents.show', $this->notification->document),
            default => route('login'),
        };
    }
}
