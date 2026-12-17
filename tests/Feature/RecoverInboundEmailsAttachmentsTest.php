<?php

namespace Tests\Feature;

use App\Console\Commands\RecoverInboundEmailsCommand;
use App\Enums\UserRole;
use App\Models\Customer;
use App\Models\Story;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Mail;
use Tests\Support\FakeInboundAttachment;
use Tests\Support\FakeInboundMessage;
use Tests\TestCase;

/**
 * Il recupero deve trattare allegati e immagini inline come fa il job della posta
 * (oc:9187, R8): senza, i ticket recuperati mostrano immagini rotte e perdono i file.
 */
class RecoverInboundEmailsAttachmentsTest extends TestCase
{
    use DatabaseTransactions;

    private User $sender;

    protected function setUp(): void
    {
        parent::setUp();

        $customer = Customer::factory()->create();
        $this->sender = User::factory()->create([
            'roles' => [UserRole::Customer],
            'customer_id' => $customer->id,
            'email' => 'allegati-'.uniqid().'@esempio.test',
        ]);
    }

    private function runWith(array $messages): void
    {
        $command = new class($messages) extends RecoverInboundEmailsCommand
        {
            public function __construct(private array $fake)
            {
                parent::__construct();
            }

            protected function fetchMessages(string $sender, string $since): iterable
            {
                return $this->fake;
            }
        };

        $this->app[\Illuminate\Contracts\Console\Kernel::class]->registerCommand($command);

        $this->artisan('orchestrator:recover-inbound-emails', [
            'sender' => $this->sender->email,
            '--since' => '2026-11-01',
            '--write' => true,
        ])->assertSuccessful();
    }

    /** Un PNG minimo valido. */
    private function pngBytes(): string
    {
        return base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
    }

    public function test_an_inline_image_is_embedded_instead_of_leaving_a_broken_cid_reference()
    {
        Mail::fake();

        $this->runWith([
            new FakeInboundMessage(
                'con-immagine@esempio.test',
                'Segnalazione con schermata',
                '<p>Ecco cosa vedo:</p><img src="cid:schermata123">',
                null,
                [],
                [new FakeInboundAttachment('schermata.png', 'image/png', $this->pngBytes(), 'schermata123')]
            ),
        ]);

        $story = Story::where('inbound_message_id', 'con-immagine@esempio.test')->firstOrFail();

        $this->assertStringNotContainsString('cid:', $story->customer_request, 'Il riferimento cid: lascia un\'immagine rotta.');
        $this->assertStringContainsString('data:image/png;base64,', $story->customer_request);
    }

    public function test_inline_images_without_a_content_id_are_matched_by_position()
    {
        Mail::fake();

        // Gmail a volte non espone il content-id degli allegati inline: il corpo cita tre
        // immagini e gli allegati arrivano senza id, tutti con lo stesso nome.
        $this->runWith([
            new FakeInboundMessage(
                'senza-id@esempio.test',
                'Tre schermate senza content-id',
                '<p>prima</p><img src="cid:ii_aaa"><p>seconda</p><img src="cid:ii_bbb"><p>terza</p><img src="cid:ii_ccc">',
                null,
                [],
                [
                    new FakeInboundAttachment('image.png', 'image/png', $this->pngBytes()),
                    new FakeInboundAttachment('image.png', 'image/png', $this->pngBytes()),
                    new FakeInboundAttachment('image.png', 'image/png', $this->pngBytes()),
                ]
            ),
        ]);

        $story = Story::where('inbound_message_id', 'senza-id@esempio.test')->firstOrFail();

        $this->assertStringNotContainsString('cid:', $story->customer_request);
        $this->assertSame(
            3,
            substr_count($story->customer_request, 'data:image/png;base64,'),
            'Tutte e tre le immagini devono tornare in linea, nell\'ordine in cui compaiono.'
        );
    }

    public function test_references_stay_untouched_when_there_are_more_than_one_image_and_the_counts_differ()
    {
        Mail::fake();

        // Tre riferimenti e due immagini: abbinare per posizione sarebbe un indovinello, e
        // il ripiego «una sola immagine per tutti» non vale più. Il corpo resta com'è.
        $this->runWith([
            new FakeInboundMessage(
                'conteggi-diversi@esempio.test',
                'Riferimenti e immagini in numero diverso',
                '<p>a</p><img src="cid:ii_xxx"><p>b</p><img src="cid:ii_yyy"><p>c</p><img src="cid:ii_zzz">',
                null,
                [],
                [
                    new FakeInboundAttachment('image.png', 'image/png', $this->pngBytes()),
                    new FakeInboundAttachment('image.png', 'image/png', $this->pngBytes()),
                ]
            ),
        ]);

        $story = Story::where('inbound_message_id', 'conteggi-diversi@esempio.test')->firstOrFail();

        $this->assertStringContainsString('cid:', $story->customer_request);
        $this->assertSame(2, $story->getMedia('documents')->count());
    }

    public function test_an_attached_document_is_associated_to_the_story()
    {
        Mail::fake();

        $this->runWith([
            new FakeInboundMessage(
                'con-allegato@esempio.test',
                'Segnalazione con allegato',
                '<p>In allegato il file.</p>',
                null,
                [],
                [new FakeInboundAttachment('schema.png', 'image/png', $this->pngBytes())]
            ),
        ]);

        $story = Story::where('inbound_message_id', 'con-allegato@esempio.test')->firstOrFail();

        $this->assertSame(1, $story->getMedia('documents')->count(), "L'allegato deve restare attaccato al ticket.");
    }
}
