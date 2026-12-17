<?php

namespace App\Jobs\Concerns;

use Illuminate\Support\Facades\Storage;

/**
 * Trattamento di allegati e immagini inline delle email in arrivo.
 *
 * Estratto da ProcessInboundEmails (oc:9187) perché serve identico al comando di recupero:
 * senza, i ticket recuperati perdono i file allegati e mostrano le immagini rotte, dato che
 * i riferimenti «cid:» del corpo non puntano più a nulla.
 */
trait HandlesInboundEmailMedia
{
    protected function handleAttachments($attachments, $story, $logger)
    {
        foreach ($attachments as $attachment) {
            $this->associateAttachment($attachment, $story, $logger);
        }
    }

    /**
     * Return the email body as HTML, preserving formatting when possible.
     * Falls back to plain text converted to HTML.
     */
    protected function getEmailBodyAsHtml($message, array $forwardableAttachments = []): string
    {
        if (method_exists($message, 'hasHTMLBody') && $message->hasHTMLBody()) {
            $html = (string) $message->getHTMLBody();
            $html = trim($html);
            if ($html !== '') {
                return $this->embedInlineCidImagesAsDataUris($html, $forwardableAttachments);
            }
        }

        $text = '';
        if ($message->hasTextBody()) {
            $text = (string) $message->getTextBody();
        } else {
            $bodies = $message->getBodies();
            $text = is_array($bodies) ? implode("\n", $bodies) : (string) $bodies;
        }

        // Basic cleanup for common forwarded separators in plain text.
        $text = preg_replace('/---.*?---/s', '', $text);
        $text = trim($text);

        return nl2br(e($text));
    }

    /**
     * Extract attachments into a serializable array for forwarding via Laravel Mail.
     * Each item: ['name' => string, 'mime' => string|null, 'content' => string]
     */
    protected function getForwardableAttachments($message): array
    {
        if (!$message->hasAttachments()) {
            return [];
        }

        $attachments = [];
        foreach ($message->getAttachments() as $attachment) {
            try {
                $content = $attachment->getContent();
                if ($content === null || $content === '') {
                    continue;
                }
                $attachments[] = [
                    'id' => method_exists($attachment, 'getId') ? (string) $attachment->getId() : null,
                    'name' => (string) $attachment->getName(),
                    'mime' => method_exists($attachment, 'getMimeType') ? (string) $attachment->getMimeType() : null,
                    'disposition' => method_exists($attachment, 'getDisposition') ? (string) $attachment->getDisposition() : null,
                    'content' => $content,
                ];
            } catch (\Exception $e) {
                // best-effort: skip attachment if we can't read it
            }
        }

        return $attachments;
    }

    /**
     * Many email clients embed inline images via `cid:` URLs. When we forward the email,
     * those images would appear broken unless we inline them. For local debugging (Mailpit),
     * converting `cid:` references into `data:` URIs is the most robust approach.
     */
    protected function embedInlineCidImagesAsDataUris(string $html, array $attachments): string
    {
        if ($html === '' || stripos($html, 'cid:') === false || empty($attachments)) {
            return $html;
        }

        $byCandidate = [];
        $imageAttachments = [];
        foreach ($attachments as $a) {
            $id = isset($a['id']) ? trim((string) $a['id']) : '';
            // Only inline images
            $mime = isset($a['mime']) ? (string) $a['mime'] : '';
            if ($mime === '' || stripos($mime, 'image/') !== 0) {
                continue;
            }

            $imageAttachments[] = $a;

            $candidates = [];
            if ($id !== '') {
                $candidates[] = $id;
                $candidates[] = trim($id, "<> \t\r\n");
                if (str_contains($id, '@')) {
                    $candidates[] = explode('@', trim($id, "<> \t\r\n"))[0];
                }
            }
            $name = isset($a['name']) ? trim((string) $a['name']) : '';
            if ($name !== '') {
                $candidates[] = $name;
            }
            foreach ($candidates as $c) {
                $c = trim((string) $c);
                if ($c === '') {
                    continue;
                }
                $byCandidate[$c] = $a;
            }
        }

        if (empty($byCandidate) && empty($imageAttachments)) {
            return $html;
        }

        // Gmail non sempre espone il Content-ID degli allegati inline: in quel caso nessun
        // abbinamento per id è possibile, e il testo resterebbe pieno di riquadri vuoti.
        // Quando i riferimenti distinti sono tanti quante le immagini, si abbinano nell'ordine
        // in cui compaiono: è un'euristica, ma un'immagine fuori posto è comunque leggibile,
        // mentre un riquadro vuoto fa perdere il senso della frase.
        $byPosition = [];
        $senzaContentId = array_filter(
            $imageAttachments,
            fn ($a) => trim((string) ($a['id'] ?? '')) === ''
        );

        if (count($imageAttachments) > 1 && count($senzaContentId) === count($imageAttachments)) {
            preg_match_all('/\bsrc\s*=\s*["\']\s*cid:([^"\'>\s]+)\s*["\']/i', $html, $riferimenti);
            $distinti = array_values(array_unique(array_map(
                fn ($c) => trim((string) $c, "<> \t\r\n"),
                $riferimenti[1] ?? []
            )));

            if (count($distinti) === count($imageAttachments)) {
                $byPosition = array_combine($distinti, $imageAttachments);
            }
        }

        return preg_replace_callback(
            '/\bsrc\s*=\s*(["\'])\s*cid:([^"\'>\s]+)\s*\1/i',
            function ($m) use ($byCandidate, $imageAttachments, $byPosition) {
                $quote = $m[1];
                $cid = trim((string) $m[2]);
                $cid = trim($cid, "<> \t\r\n");

                $a = $byCandidate[$cid] ?? null;

                if (!$a) {
                    // Try fuzzy match (cid may be a token of the real Content-ID)
                    foreach ($byCandidate as $k => $candidateAttachment) {
                        $kNorm = trim((string) $k);
                        if ($kNorm !== '' && (str_contains($kNorm, $cid) || str_contains($cid, $kNorm))) {
                            $a = $candidateAttachment;
                            break;
                        }
                    }
                }

                // If still not found and there's exactly one inline image attachment, embed it as best effort
                if (!$a && count($imageAttachments) === 1) {
                    $a = $imageAttachments[0];
                }

                // Allegati senza Content-ID, abbinati per ordine di apparizione.
                if (!$a && isset($byPosition[$cid])) {
                    $a = $byPosition[$cid];
                }

                if (!$a) {
                    return $m[0];
                }

                $mime = (string) ($a['mime'] ?? 'application/octet-stream');
                $content = $a['content'] ?? '';
                if ($content === '') {
                    return $m[0];
                }

                $dataUri = 'data:' . $mime . ';base64,' . base64_encode($content);
                return 'src=' . $quote . $dataUri . $quote;
            },
            $html
        ) ?? $html;
    }

    protected function associateAttachment($attachment, $story, $logger)
    {
        $attachmentName = $attachment->getName();
        $mimeType = $attachment->getMimeType();

        try {
            Storage::put('public/' . $attachmentName, $attachment->getContent());
            $temporaryPath = Storage::path('public/' . $attachmentName);
            $logger->info("Percorso temporaneo: " . $temporaryPath);

            if (Storage::exists('public/' . $attachmentName)) {
                $logger->info("File temporaneo trovato: " . $temporaryPath);
                $this->addMediaToStory($mimeType, $temporaryPath, $story, $logger);
            } else {
                $logger->error("File temporaneo non trovato: " . $temporaryPath);
            }

            Storage::delete('public/' . $attachmentName);
        } catch (\Exception $e) {
            $logger->error('Error associating attachment: ' . $e->getMessage());
        }
    }

    protected function addMediaToStory($mimeType, $temporaryPath, $story, $logger)
    {
        if (
            in_array($mimeType, config('services.media-library.allowed_document_formats')) ||
            in_array($mimeType, config('services.media-library.allowed_image_formats'))
        ) {
            $logger->info("File: " . $temporaryPath . " MIME type: $mimeType");
            $story->addMedia($temporaryPath)->toMediaCollection('documents');
        } else {
            $logger->warning("Allegato non supportato con MIME type $mimeType");
        }
    }
}
