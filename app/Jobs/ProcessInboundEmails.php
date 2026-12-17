<?php

namespace App\Jobs;

use App\Models\User;
use App\Support\InboundEmailThread;
use App\Models\Story;
use App\Enums\UserRole;
use App\Enums\StoryStatus;
use App\Enums\StoryType;
use Illuminate\Bus\Queueable;
use Webklex\IMAP\Facades\Client;
use App\Mail\NotRegisteredTicket;
use App\Mail\CustomerStoryFromMail;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use App\Mail\OrchestratorUserNotFound;
use Illuminate\Support\Facades\Storage;
use App\Jobs\Concerns\HandlesInboundEmailMedia;
use Illuminate\Contracts\Queue\ShouldQueue;

class ProcessInboundEmails implements ShouldQueue
{
    use HandlesInboundEmailMedia;
    use Queueable;

    public function handle()
    {
        $logger = Log::channel('process_inbound_emails');
        $client = Client::account('default');
        $client->connect();

        $messages = $this->getUnseenMessages($client);
        $logger->info('Numero di email da elaborare: ' . $messages->count());

        if ($messages->isEmpty()) {
            $logger->info('Nessun nuovo messaggio da elaborare');
            return;
        }

        foreach ($messages as $message) {
            $this->processMessage($message, $logger);
        }

        $client->disconnect();
    }

    private function getUnseenMessages($client)
    {
        $folder = $client->getFolder('INBOX');
        return $folder->query()->unseen()->get();
    }

    private function processMessage($message, $logger)
    {
        $story = $this->createOrchestratorStoryFromMail($message, $logger);
        $attachments = $message->hasAttachments() ? $message->getAttachments() : [];

        if ($story) {
            $this->handleAttachments($attachments, $story, $logger);
            $message->setFlag('Seen');
        }
    }

    private function createOrchestratorStoryFromMail($message, $logger)
    {
        try {
            $userEmail = $message->getFrom()[0]->mail;
            $subject = $this->decodeSubject($message->getSubject());
            $forwardableAttachments = $this->getForwardableAttachments($message);
            $body = $this->getEmailBodyAsHtml($message, $forwardableAttachments);

            // Una risposta a un ticket esistente non ne apre un altro (oc:9187, R7): vale
            // anche quando il mittente non è un utente di Orchestrator, perché chi risponde
            // può essere in copia senza avere un account.
            $existingStory = InboundEmailThread::findStory(
                InboundEmailThread::referencedMessageIds(
                    $this->headerValue($message, 'in_reply_to'),
                    $this->headerValue($message, 'references')
                )
            );

            if ($existingStory) {
                $existingStory->addInboundResponse($userEmail, InboundEmailThread::stripQuotedText($body));
                $logger->info('Risposta di ' . $userEmail . ' agganciata alla story ID ' . $existingStory->id . '.');

                return $existingStory;
            }

            $user = User::where('email', $userEmail)->first();

            if (!$user) {
                // Thread nuovo da mittente sconosciuto: comportamento invariato (R10).
                $this->handleUnregisteredUser($userEmail, $subject, $body, $forwardableAttachments, $logger);
                $message->setFlag('Seen');
                return null;
            }

            return $this->createStory($user, $subject, $body, $logger, $this->headerValue($message, 'message_id'));
        } catch (\Exception $e) {
            $logger->error('Error creating story: ' . $e->getMessage());
        }
    }

    private function decodeSubject($subject)
    {
        $subject = mb_decode_mimeheader($subject);
        return preg_replace('/^Fwd:\s*/', '', $subject);
    }

    /**
     * In the "unregistered sender" scenario we don't create any ticket, but we still
     * notify the sender and the developers. We also forward attachments (if any).
     */
    private function handleUnregisteredUser(string $userEmail, string $subject, string $body, array $attachments, $logger): void
    {
        $logger->warning("Nessun utente trovato per l'email: $userEmail");
        Mail::to($userEmail)->send(new OrchestratorUserNotFound($subject, $attachments));

        $developers = User::whereJsonContains('roles', UserRole::Developer)->get();
        foreach ($developers as $developer) {
            Mail::to($developer->email)->send(new NotRegisteredTicket($userEmail, $subject, $body, $attachments));
        }
    }

    /**
     * Valore di un header del messaggio, come stringa, o null se assente.
     *
     * Webklex restituisce un oggetto Attribute, non una stringa: il cast esplicito evita
     * di passare un oggetto alle funzioni che si aspettano testo.
     */
    private function headerValue($message, string $header): ?string
    {
        try {
            $value = trim((string) $message->get($header));
        } catch (\Throwable $e) {
            return null;
        }

        return $value !== '' ? $value : null;
    }

    private function createStory($user, $subject, $body, $logger, ?string $inboundMessageId = null)
    {
        $story = new Story();
        $story->name = $subject;
        $story->customer_request = $body;
        $story->type = StoryType::Helpdesk;
        $story->status = StoryStatus::New;
        $story->creator_id = $user->id;
        // Identificativo del messaggio che ha aperto il ticket: è la chiave con cui le
        // risposte successive lo ritrovano (oc:9187, R7).
        $story->inbound_message_id = $inboundMessageId
            ? trim($inboundMessageId, '<> ')
            : null;
        $story->save();
        $logger->info('Story ID ' . $story->id . ' creata.');

        // La conferma di apertura va a tutti gli utenti del cliente (oc:9187, R6): chi ha
        // scritto e i suoi colleghi, che del ticket devono sapere.
        foreach ($story->notificationRecipientIds([$user->id]) as $recipientId) {
            $recipient = User::find($recipientId);
            if (! $recipient) {
                continue;
            }

            try {
                Mail::to($recipient->email)->send(new CustomerStoryFromMail($story));
            } catch (\Exception $e) {
                $logger->error('Conferma apertura non inviata a ' . $recipient->email . ': ' . $e->getMessage());
            }
        }

        return $story;
    }

}
