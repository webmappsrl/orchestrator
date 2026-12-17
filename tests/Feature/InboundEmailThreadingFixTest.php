<?php

namespace Tests\Feature;

use App\Enums\StoryStatus;
use App\Enums\UserRole;
use App\Models\Customer;
use App\Models\Story;
use App\Models\User;
use App\Support\InboundEmailThread;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * Correzioni emerse dalla review di oc:9187 sul threading delle email.
 */
class InboundEmailThreadingFixTest extends TestCase
{
    use DatabaseTransactions;

    /**
     * Webklex toglie le parentesi angolari e unisce References con ", ":
     * è questa la forma che arriva davvero al codice.
     */
    public function test_message_ids_are_extracted_from_the_form_webklex_produces()
    {
        $ids = InboundEmailThread::referencedMessageIds(
            'abc@mail.test',
            'first@mail.test, abc@mail.test'
        );

        $this->assertSame(['abc@mail.test', 'first@mail.test'], $ids);
    }

    public function test_message_ids_are_extracted_from_an_array_header()
    {
        $ids = InboundEmailThread::referencedMessageIds(null, ['first@mail.test', 'abc@mail.test']);

        $this->assertSame(['first@mail.test', 'abc@mail.test'], $ids);
    }

    public function test_a_story_is_found_through_the_webklex_form()
    {
        $story = Story::factory()->create(['inbound_message_id' => 'chain-'.uniqid().'@mail.test']);

        $found = InboundEmailThread::findStory(InboundEmailThread::referencedMessageIds(
            'reply@mail.test',
            'reply@mail.test, '.$story->inbound_message_id
        ));

        $this->assertNotNull($found, 'La risposta oltre il primo livello deve agganciarsi al ticket.');
        $this->assertSame($story->id, $found->id);
    }

    public function test_the_nearest_referenced_story_wins()
    {
        $older = Story::factory()->create(['inbound_message_id' => 'older-'.uniqid().'@mail.test']);
        $nearer = Story::factory()->create(['inbound_message_id' => 'nearer-'.uniqid().'@mail.test']);

        $found = InboundEmailThread::findStory([$nearer->inbound_message_id, $older->inbound_message_id]);

        $this->assertSame($nearer->id, $found->id, 'Vince il primo id citato, non quello che capita.');
    }

    public function test_quoted_html_is_removed_from_a_single_line_body()
    {
        $body = '<div dir="ltr">Grazie, confermo.</div><div class="gmail_quote">Il giorno 17 dic 2026 ha scritto:<blockquote class="gmail_quote">testo precedente</blockquote></div>';

        $stripped = InboundEmailThread::stripQuotedText($body);

        $this->assertStringContainsString('Grazie, confermo.', $stripped);
        $this->assertStringNotContainsString('testo precedente', $stripped);
    }

    public function test_a_body_quoted_on_top_is_never_emptied()
    {
        $body = "Da: Mario Rossi\n> testo citato\n\nRispondo qui sotto.";

        $stripped = InboundEmailThread::stripQuotedText($body);

        $this->assertNotSame('', trim($stripped), 'Meglio il corpo intero che una risposta vuota.');
        $this->assertStringContainsString('Rispondo qui sotto.', $stripped);
    }

    public function test_an_inbound_response_notifies_the_assignee_and_the_tester()
    {
        $customer = Customer::factory()->create();
        $member = User::factory()->create(['roles' => [UserRole::Customer], 'customer_id' => $customer->id]);
        $developer = User::factory()->create(['roles' => [UserRole::Developer]]);
        $tester = User::factory()->create(['roles' => [UserRole::Developer]]);

        $story = Story::factory()->create([
            'creator_id' => $member->id,
            'user_id' => $developer->id,
            'tester_id' => $tester->id,
            'status' => StoryStatus::Released,
        ]);

        $ids = $story->inboundResponseRecipientIds($member->id);

        $this->assertContains($developer->id, $ids, "L'assegnatario deve sapere che il cliente ha risposto.");
        $this->assertContains($tester->id, $ids);
        $this->assertNotContains($member->id, $ids, 'Chi ha scritto non riceve la propria risposta.');
    }

    public function test_an_inbound_response_reopens_a_released_story()
    {
        $customer = Customer::factory()->create();
        $member = User::factory()->create(['roles' => [UserRole::Customer], 'customer_id' => $customer->id]);
        $story = Story::factory()->create([
            'creator_id' => $member->id,
            'status' => StoryStatus::Released,
        ]);

        $story->addInboundResponse($member->email, '<p>non è risolto</p>');

        $this->assertSame(
            StoryStatus::Todo->value,
            (string) ($story->fresh()->status->value ?? $story->fresh()->status),
            'Una risposta del cliente riporta il ticket in lavorazione, come dall\'interfaccia.'
        );
    }
}
