<?php

namespace App\Console\Commands;

use App\Enums\StoryStatus;
use App\Jobs\Concerns\HandlesInboundEmailMedia;
use App\Enums\StoryType;
use App\Models\Story;
use App\Models\User;
use App\Support\InboundEmailThread;
use Illuminate\Console\Command;
use Webklex\IMAP\Facades\Client;

/**
 * Recupera i ticket mai creati a partire dalle email già arrivate (oc:9187, R8 e R9).
 *
 * Si esegue indicando mittente e data di partenza. Senza `--write` non scrive nulla: mostra
 * soltanto cosa creerebbe, ed è questa la forma predefinita. In nessun caso manda email:
 * i ticket recuperati riguardano richieste di settimane prima, e una conferma di apertura
 * che arriva oggi confonderebbe chi l'ha scritta.
 */
class RecoverInboundEmailsCommand extends Command
{
    use HandlesInboundEmailMedia;

    protected $signature = 'orchestrator:recover-inbound-emails
                            {sender : Indirizzo del mittente di cui recuperare le email}
                            {--since= : Data di partenza, nel formato AAAA-MM-GG}
                            {--write : Crea davvero i ticket; senza questa opzione non scrive nulla}';

    protected $description = 'Crea i ticket mancanti dalle email di un mittente, a partire da una data. Di prova se non si passa --write.';

    public function handle(): int
    {
        $sender = (string) $this->argument('sender');
        $since = $this->option('since');
        $write = (bool) $this->option('write');

        if (! $since) {
            $this->error('Indica la data di partenza con --since=AAAA-MM-GG.');

            return self::FAILURE;
        }

        $user = User::where('email', $sender)->first();

        if (! $user) {
            $this->error("Nessun utente con l'indirizzo $sender: associalo a un cliente prima di recuperare.");

            return self::FAILURE;
        }

        if (! $write) {
            $this->warn('Esecuzione di prova: non verrà scritto né inviato nulla. Aggiungi --write per creare i ticket.');
        }

        $messages = $this->fetchMessages($sender, $since);
        $created = 0;
        $skipped = 0;

        foreach ($messages as $message) {
            $messageId = trim((string) $message->get('message_id'), '<> ');
            $subject = mb_decode_mimeheader((string) $message->getSubject());

            if ($messageId !== '' && $this->alreadyRecovered($messageId)) {
                $this->line("· saltata (già recuperata): $subject");
                $skipped++;
                continue;
            }

            // Una risposta a un ticket esistente non diventa un ticket nuovo.
            $referenced = InboundEmailThread::findStory(InboundEmailThread::referencedMessageIds(
                (string) $message->get('in_reply_to'),
                (string) $message->get('references')
            ));

            if ($referenced) {
                $this->line("· saltata (risposta al ticket {$referenced->id}): $subject");
                $skipped++;
                continue;
            }

            $this->info(($write ? '+ creo: ' : '+ creerei: ').$subject);

            if ($write) {
                // Stesso trattamento del job della posta: le immagini inline vanno incorporate
                // nel corpo e gli allegati associati al ticket, altrimenti il ticket recuperato
                // mostra immagini rotte e perde i file.
                $attachments = $this->getForwardableAttachments($message);
                $body = $this->getEmailBodyAsHtml($message, $attachments);

                $story = $this->recoverStory($user, $subject, $body, $messageId !== '' ? $messageId : null);

                if ($message->hasAttachments()) {
                    $this->handleAttachments($message->getAttachments(), $story, $this->mediaLogger());
                }

                $this->line('  → ticket '.$story->id.($attachments !== [] ? ' ('.count($attachments).' allegati)' : ''));
            }

            $created++;
        }

        $this->newLine();
        $this->info($write
            ? "Recupero concluso: $created ticket creati, $skipped saltati."
            : "Esecuzione di prova conclusa: $created ticket da creare, $skipped saltati. Nessuna scrittura, nessuna email.");

        return self::SUCCESS;
    }

    /**
     * Il canale su cui i metodi condivisi scrivono: lo stesso del job della posta.
     */
    private function mediaLogger()
    {
        return \Illuminate\Support\Facades\Log::channel('process_inbound_emails');
    }

    /**
     * Il messaggio ha già prodotto un ticket.
     */
    public function alreadyRecovered(string $messageId): bool
    {
        return Story::where('inbound_message_id', $messageId)->exists();
    }

    /**
     * Crea il ticket senza inviare alcuna email, a differenza del percorso normale.
     */
    public function recoverStory(User $user, string $subject, string $body, ?string $messageId): Story
    {
        $story = new Story();
        $story->name = $subject;
        $story->customer_request = $body;
        $story->type = StoryType::Helpdesk;
        $story->status = StoryStatus::New;
        $story->creator_id = $user->id;
        $story->inbound_message_id = $messageId;
        $story->save();

        // creator_id viene sovrascritto dall'hook created quando c'è un utente autenticato:
        // qui il ticket è di chi ha scritto l'email, non di chi lancia il comando.
        if ($story->creator_id !== $user->id) {
            $story->creator_id = $user->id;
            $story->saveQuietly();
        }

        return $story->fresh();
    }

    /**
     * Le email del mittente indicato, dalla data indicata in poi, lette o no.
     *
     * Protetta per poter essere sostituita nei test: la connessione IMAP è l'unica parte
     * del comando che non si può esercitare senza una casella vera.
     *
     * @return iterable<mixed>
     */
    protected function fetchMessages(string $sender, string $since): iterable
    {
        $client = Client::account('default');
        $client->connect();

        return $client->getFolder('INBOX')
            ->query()
            ->from($sender)
            ->since($since)
            ->get();
    }
}
