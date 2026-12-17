<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Customer;
use App\Models\Story;
use App\Models\User;
use App\Support\InboundEmailThread;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * Le risposte via email si attaccano al ticket esistente (oc:9187, R7 e R10).
 */
class InboundEmailThreadingTest extends TestCase
{
    use DatabaseTransactions;

    public function test_message_ids_are_extracted_from_in_reply_to_and_references()
    {
        $ids = InboundEmailThread::referencedMessageIds(
            '<abc@mail.test>',
            '<first@mail.test> <abc@mail.test>'
        );

        $this->assertSame(['abc@mail.test', 'first@mail.test'], $ids);
    }

    public function test_message_ids_are_empty_when_the_headers_are_absent()
    {
        $this->assertSame([], InboundEmailThread::referencedMessageIds(null, null));
    }

    public function test_a_story_is_found_through_any_referenced_message_id()
    {
        $story = Story::factory()->create(['inbound_message_id' => 'known-'.uniqid().'@mail.test']);

        $found = InboundEmailThread::findStory([
            'unknown@mail.test',
            $story->inbound_message_id,
        ]);

        $this->assertNotNull($found);
        $this->assertSame($story->id, $found->id);
    }

    public function test_no_story_is_found_for_unknown_message_ids()
    {
        $this->assertNull(InboundEmailThread::findStory(['nothing@mail.test']));
    }

    public function test_quoted_text_is_removed_from_the_reply_body()
    {
        $body = "Grazie, confermo.\n\nIl giorno 17 dic 2026, Webmapp ha scritto:\n> testo precedente\n> altra riga";

        $this->assertSame('Grazie, confermo.', InboundEmailThread::stripQuotedText($body));
    }

    public function test_a_body_without_quotations_is_left_untouched()
    {
        $body = "Buongiorno,\nsegnalo un problema.";

        $this->assertSame($body, InboundEmailThread::stripQuotedText($body));
    }

    public function test_an_inbound_response_is_prepended_to_the_customer_request()
    {
        $customer = Customer::factory()->create();
        $member = User::factory()->create([
            'roles' => [UserRole::Customer],
            'customer_id' => $customer->id,
        ]);
        $story = Story::factory()->create([
            'creator_id' => $member->id,
            'customer_request' => '<p>richiesta originale</p>',
        ]);

        $story->addInboundResponse('qualcuno@esterno.test', '<p>nuova risposta</p>');

        $fresh = $story->fresh();
        $this->assertStringContainsString('nuova risposta', $fresh->customer_request);
        $this->assertStringContainsString('richiesta originale', $fresh->customer_request);
        $this->assertLessThan(
            strpos($fresh->customer_request, 'richiesta originale'),
            strpos($fresh->customer_request, 'nuova risposta'),
            'La risposta più recente va in testa, come fa addResponse().'
        );
    }
}
