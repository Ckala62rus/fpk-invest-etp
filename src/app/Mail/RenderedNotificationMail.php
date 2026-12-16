<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Письмо из отрендеренного HTML-шаблона notification_templates.
 */
class RenderedNotificationMail extends Mailable
{
    use Queueable;
    use SerializesModels;

    /**
     * @param string $subjectLine Тема письма
     * @param string $bodyHtml HTML-тело
     * @param list<array{path: string, name: string, mime: string}> $inviteAttachments Вложения с private-диска
     * @return void
     */
    public function __construct(
        public string $subjectLine,
        public string $bodyHtml,
        public array $inviteAttachments = [],
    ) {
    }

    /**
     * @return Envelope
     */
    public function envelope(): Envelope
    {
        return new Envelope(
            subject: $this->subjectLine,
        );
    }

    /**
     * @return Content
     */
    public function content(): Content
    {
        return new Content(
            htmlString: $this->bodyHtml,
        );
    }

    /**
     * @return list<Attachment>
     */
    public function attachments(): array
    {
        return array_map(
            fn (array $attachment): Attachment => Attachment::fromStorageDisk('local', $attachment['path'])
                ->as($attachment['name'])
                ->withMime($attachment['mime']),
            $this->inviteAttachments,
        );
    }
}
