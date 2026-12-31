<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class LoginOtpMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public readonly string $recipientName;

    public readonly string $supportEmail;

    public readonly string $appName;

    public readonly int $expiryMinutes;

    public function __construct(
        public readonly string $code,
        ?string $recipientName = null,
        ?string $supportEmail = null,
        ?int $expiryMinutes = null,
    ) {
        $this->recipientName = trim((string) $recipientName) !== ''
            ? trim((string) $recipientName)
            : 'there';
        $this->supportEmail = trim((string) $supportEmail) !== ''
            ? trim((string) $supportEmail)
            : 'hello@example.com';

        $configuredAppName = trim((string) config('app.name'));
        $this->appName = $configuredAppName !== '' && $configuredAppName !== 'Laravel'
            ? $configuredAppName
            : 'OrangeFlow';
        $this->expiryMinutes = $expiryMinutes ?? 1;
    }

    /**
     * Get the message envelope.
     */
    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Your OrangeFlow sign-in code',
        );
    }

    /**
     * Get the message content definition.
     */
    public function content(): Content
    {
        return new Content(
            view: 'emails.login-otp',
        );
    }

    /**
     * Get the attachments for the message.
     *
     * @return array<int, Attachment>
     */
    public function attachments(): array
    {
        return [];
    }
}
