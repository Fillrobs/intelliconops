<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class ApprovalRequiredMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $subject_line,
        public ?string $body,
        public array $context,
        public ?string $actionUrl,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: "[IntelliconOps] {$this->subject_line}");
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'mail.approval-required',
            with: [
                'body' => $this->body,
                'context' => $this->context,
                'actionUrl' => $this->actionUrl,
            ],
        );
    }
}
