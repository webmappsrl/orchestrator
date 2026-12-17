<?php

namespace Tests\Support;

/**
 * Allegato finto con la superficie di Webklex che il codice usa.
 */
class FakeInboundAttachment
{
    public function __construct(
        private string $name,
        private string $mimeType,
        private string $content,
        private ?string $contentId = null,
    ) {}

    public function getName(): string
    {
        return $this->name;
    }

    public function getMimeType(): string
    {
        return $this->mimeType;
    }

    public function getContent(): string
    {
        return $this->content;
    }

    public function getId()
    {
        return $this->contentId;
    }

    public function getAttributes(): array
    {
        return ['id' => $this->contentId, 'name' => $this->name];
    }
}
