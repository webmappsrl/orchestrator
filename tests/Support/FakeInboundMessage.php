<?php

namespace Tests\Support;

/**
 * Messaggio finto con la stessa superficie che il comando usa di Webklex.
 *
 * Riproduce il comportamento vero della libreria: le parentesi angolari sono già tolte e
 * `references` è un elenco di valori che, passato a stringa, si unisce con ", ".
 */
class FakeInboundMessage
{
    public function __construct(
        private string $messageId,
        private string $subject,
        private string $body,
        private ?string $inReplyTo = null,
        private array $references = [],
        private array $attachments = [],
    ) {}

    public function hasAttachments(): bool
    {
        return $this->attachments !== [];
    }

    public function getAttachments()
    {
        return collect($this->attachments);
    }

    public function hasTextBody(): bool
    {
        return true;
    }

    public function getBodies()
    {
        return [$this->body];
    }

    public function get(string $key)
    {
        return match ($key) {
            'message_id' => $this->messageId,
            'in_reply_to' => $this->inReplyTo ?? '',
            'references' => implode(', ', $this->references),
            default => '',
        };
    }

    public function getSubject(): string
    {
        return $this->subject;
    }

    public function hasHTMLBody(): bool
    {
        return str_contains($this->body, '<');
    }

    public function getHTMLBody(): string
    {
        return $this->body;
    }

    public function getTextBody(): string
    {
        return strip_tags($this->body);
    }
}
