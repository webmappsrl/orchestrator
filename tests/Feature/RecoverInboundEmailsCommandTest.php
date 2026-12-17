<?php

namespace Tests\Feature;

use App\Console\Commands\RecoverInboundEmailsCommand;
use App\Enums\StoryStatus;
use App\Enums\StoryType;
use App\Enums\UserRole;
use App\Models\Customer;
use App\Models\Story;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Recupero dei ticket mai creati, per mittente e data (oc:9187, R8 e R9).
 */
class RecoverInboundEmailsCommandTest extends TestCase
{
    use DatabaseTransactions;

    private function command(): RecoverInboundEmailsCommand
    {
        return app(RecoverInboundEmailsCommand::class);
    }

    public function test_an_already_recovered_message_is_skipped()
    {
        $messageId = 'already-'.uniqid().'@mail.test';
        Story::factory()->create(['inbound_message_id' => $messageId]);

        $this->assertTrue($this->command()->alreadyRecovered($messageId));
    }

    public function test_an_unknown_message_is_not_skipped()
    {
        $this->assertFalse($this->command()->alreadyRecovered('never-seen@mail.test'));
    }

    public function test_recovering_creates_the_story_without_sending_any_email()
    {
        Mail::fake();
        $customer = Customer::factory()->create();
        $sender = User::factory()->create([
            'roles' => [UserRole::Customer],
            'customer_id' => $customer->id,
        ]);
        User::factory()->create([
            'roles' => [UserRole::Customer],
            'customer_id' => $customer->id,
        ]);

        $messageId = 'recovered-'.uniqid().'@mail.test';
        $story = $this->command()->recoverStory($sender, 'Oggetto arretrato', '<p>corpo</p>', $messageId);

        $this->assertNotNull($story);
        $this->assertSame($sender->id, $story->creator_id);
        $this->assertSame($messageId, $story->inbound_message_id);
        $this->assertSame(StoryType::Helpdesk->value, (string) ($story->type->value ?? $story->type));
        $this->assertSame(StoryStatus::New->value, (string) ($story->status->value ?? $story->status));
        Mail::assertNothingSent();
    }

    public function test_the_command_runs_in_dry_run_by_default()
    {
        $definition = $this->command()->getDefinition();

        $this->assertFalse(
            $definition->getOption('write')->acceptValue(),
            '--write è un interruttore: la forma predefinita, senza, non scrive.'
        );
        $this->assertTrue($definition->hasOption('since'));
        $this->assertTrue($definition->hasArgument('sender'));
    }
}
