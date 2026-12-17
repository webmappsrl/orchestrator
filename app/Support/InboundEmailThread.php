<?php

namespace App\Support;

use App\Models\Story;

/**
 * Aggancio delle risposte via email al ticket che le ha originate (oc:9187, R7).
 *
 * Una risposta porta negli header `In-Reply-To` e `References` gli identificativi dei
 * messaggi a cui risponde: se uno di quelli è l'identificativo con cui un ticket è nato,
 * la risposta appartiene a quel ticket e non ne apre uno nuovo.
 */
class InboundEmailThread
{
    /**
     * Identificativi citati dagli header, senza parentesi angolari e senza doppioni.
     * L'ordine è quello di rilevanza: prima il messaggio a cui si risponde, poi la catena.
     *
     * @return array<int, string>
     */
    public static function referencedMessageIds($inReplyTo, $references): array
    {
        $ids = [];

        foreach ([$inReplyTo, $references] as $header) {
            if ($header === null || $header === '') {
                continue;
            }

            // Webklex consegna `references` come elenco di valori, e nel passaggio a stringa
            // li unisce con ", ": gli identificativi vanno separati su virgole e spazi, non
            // solo su spazi, altrimenti restano con la virgola attaccata e non corrispondono
            // più a nessun ticket.
            $values = is_array($header) ? $header : [(string) $header];

            foreach ($values as $value) {
                $value = (string) $value;

                // Le parentesi angolari ci sono negli header grezzi e non nel parsing di
                // Webklex, che le toglie: vanno accettate entrambe le forme.
                foreach (preg_split('/[\s,;]+/', $value, -1, PREG_SPLIT_NO_EMPTY) as $candidate) {
                    $candidate = trim($candidate, '<>, ');

                    if ($candidate !== '') {
                        $ids[] = $candidate;
                    }
                }
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * Il ticket nato da uno degli identificativi citati, se esiste.
     *
     * Gli identificativi si consultano nell'ordine ricevuto: il primo è il messaggio a cui
     * si risponde, e se più di uno corrisponde a un ticket vince il più vicino, non quello
     * che il database restituisce per primo.
     *
     * @param  array<int, string>  $messageIds
     */
    public static function findStory(array $messageIds): ?Story
    {
        foreach ($messageIds as $messageId) {
            $story = Story::where('inbound_message_id', $messageId)->first();

            if ($story) {
                return $story;
            }
        }

        return null;
    }

    /**
     * Il testo della risposta senza la parte citata del messaggio precedente.
     *
     * Taglia dalla prima riga di citazione in poi: le righe che iniziano con «>» e le
     * righe di introduzione che i client di posta antepongono alla citazione.
     */
    public static function stripQuotedText(string $body): string
    {
        $stripped = static::stripQuotedHtml($body);
        $stripped = static::stripQuotedLines($stripped);

        // Mai restituire il vuoto: un client che cita in testa al messaggio farebbe perdere
        // del tutto la risposta, e la mail in arrivo viene poi marcata come letta.
        return trim(strip_tags($stripped)) !== '' ? $stripped : $body;
    }

    /**
     * Toglie i blocchi di citazione dei corpi HTML, che spesso stanno su una riga sola e
     * sfuggono quindi a qualsiasi taglio basato sulle righe.
     */
    private static function stripQuotedHtml(string $body): string
    {
        $patterns = [
            '/<blockquote\b.*$/is',
            '/<div[^>]*class="[^"]*gmail_quote[^"]*".*$/is',
            '/<div[^>]*id="(?:divRplyFwdMsg|appendonsend)".*$/is',
            '/<hr[^>]*id="stopSpelling".*$/is',
        ];

        return preg_replace($patterns, '', $body) ?? $body;
    }

    /**
     * Toglie la parte citata dei corpi di testo: le righe che iniziano con «>» e la riga di
     * introduzione che i client antepongono alla citazione.
     */
    private static function stripQuotedLines(string $body): string
    {
        $lines = preg_split('/\R/', $body);
        $kept = [];

        foreach ($lines as $line) {
            $trimmed = trim(strip_tags($line));

            if (str_starts_with($trimmed, '>')) {
                break;
            }

            if (preg_match('/^(Il giorno .*ha scritto:|On .*wrote:|-{2,}\s*Messaggio originale\s*-{2,}|Da:\s)/iu', $trimmed)) {
                break;
            }

            $kept[] = $line;
        }

        return rtrim(implode("\n", $kept));
    }
}
