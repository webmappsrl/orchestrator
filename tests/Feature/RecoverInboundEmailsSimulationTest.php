<?php

namespace Tests\Feature;

use App\Console\Commands\RecoverInboundEmailsCommand;
use App\Enums\UserRole;
use App\Models\Customer;
use App\Models\Story;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Mail;
use Tests\Support\FakeInboundMessage;
use Tests\TestCase;

/**
 * Simulazione completa del recupero, con messaggi finti al posto della casella IMAP
 * (oc:9187, R8 e R9): è l'unico modo di esercitare il comando senza credenziali vere.
 */
class RecoverInboundEmailsSimulationTest extends TestCase
{
    use DatabaseTransactions;

    private User $sender;

    protected function setUp(): void
    {
        parent::setUp();

        $customer = Customer::factory()->create(['name' => 'Forestas (finto)']);
        $this->sender = User::factory()->create([
            'name' => 'Mittente di prova',
            'roles' => [UserRole::Customer],
            'customer_id' => $customer->id,
            'email' => 'mittente-'.uniqid().'@esempio.test',
        ]);
    }

    private function registerCommandWith(array $messages): void
    {
        $command = new class($messages) extends RecoverInboundEmailsCommand
        {
            public function __construct(private array $fakeMessages)
            {
                parent::__construct();
            }

            protected function fetchMessages(string $sender, string $since): iterable
            {
                return $this->fakeMessages;
            }
        };

        $this->app[\Illuminate\Contracts\Console\Kernel::class]->registerCommand($command);
    }

    public function test_the_dry_run_lists_what_it_would_create_and_writes_nothing()
    {
        Mail::fake();
        $before = Story::count();

        $this->registerCommandWith([
            new FakeInboundMessage('arretrata-1@esempio.test', 'Mappa non si carica', '<p>Buongiorno, la mappa non si carica.</p>'),
            new FakeInboundMessage('arretrata-2@esempio.test', 'Errore in esportazione', '<p>Esportando il GPX va in errore.</p>'),
        ]);

        $this->artisan('orchestrator:recover-inbound-emails', [
            'sender' => $this->sender->email,
            '--since' => '2026-11-01',
        ])
            ->expectsOutputToContain('Esecuzione di prova')
            ->expectsOutputToContain('creerei: Mappa non si carica')
            ->expectsOutputToContain('creerei: Errore in esportazione')
            ->assertSuccessful();

        $this->assertSame($before, Story::count(), 'La prova non deve creare niente.');
        Mail::assertNothingSent();
    }

    public function test_with_write_it_creates_the_tickets_and_sends_no_email()
    {
        Mail::fake();

        $this->registerCommandWith([
            new FakeInboundMessage('da-creare@esempio.test', 'Richiesta arretrata', '<p>corpo</p>'),
        ]);

        $this->artisan('orchestrator:recover-inbound-emails', [
            'sender' => $this->sender->email,
            '--since' => '2026-11-01',
            '--write' => true,
        ])->assertSuccessful();

        $story = Story::where('inbound_message_id', 'da-creare@esempio.test')->first();

        $this->assertNotNull($story);
        $this->assertSame('Richiesta arretrata', $story->name);
        $this->assertSame($this->sender->id, $story->creator_id);
        Mail::assertNothingSent();
    }

    public function test_running_it_twice_creates_no_duplicates()
    {
        Mail::fake();
        $this->registerCommandWith([
            new FakeInboundMessage('una-sola-volta@esempio.test', 'Una sola volta', '<p>corpo</p>'),
        ]);

        $this->artisan('orchestrator:recover-inbound-emails', [
            'sender' => $this->sender->email, '--since' => '2026-11-01', '--write' => true,
        ])->assertSuccessful();

        $this->registerCommandWith([
            new FakeInboundMessage('una-sola-volta@esempio.test', 'Una sola volta', '<p>corpo</p>'),
        ]);

        $this->artisan('orchestrator:recover-inbound-emails', [
            'sender' => $this->sender->email, '--since' => '2026-11-01', '--write' => true,
        ])
            ->expectsOutputToContain('saltata (già recuperata)')
            ->assertSuccessful();

        $this->assertSame(1, Story::where('inbound_message_id', 'una-sola-volta@esempio.test')->count());
    }

    public function test_a_reply_to_an_existing_ticket_is_not_recovered_as_a_new_one()
    {
        Mail::fake();
        $existing = Story::factory()->create([
            'creator_id' => $this->sender->id,
            'inbound_message_id' => 'originale@esempio.test',
        ]);

        $this->registerCommandWith([
            new FakeInboundMessage(
                'risposta@esempio.test',
                'Re: richiesta',
                '<p>aggiungo un dettaglio</p>',
                'originale@esempio.test',
                ['originale@esempio.test']
            ),
        ]);

        $this->artisan('orchestrator:recover-inbound-emails', [
            'sender' => $this->sender->email, '--since' => '2026-11-01', '--write' => true,
        ])
            ->expectsOutputToContain('saltata (risposta al ticket '.$existing->id.')')
            ->assertSuccessful();

        $this->assertNull(Story::where('inbound_message_id', 'risposta@esempio.test')->first());
    }

    public function test_an_unknown_sender_is_refused()
    {
        $this->registerCommandWith([]);

        $this->artisan('orchestrator:recover-inbound-emails', [
            'sender' => 'nessuno@esempio.test', '--since' => '2026-11-01',
        ])->assertFailed();
    }
}
