<?php

namespace Tests\Feature;

use App\Enums\StoryStatus;
use App\Enums\UserRole;
use App\Models\Customer;
use App\Models\Story;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * I ticket di un cliente includono quelli di tutti i suoi utenti (oc:9187, R3).
 */
class CustomerOpenTicketsTest extends TestCase
{
    use DatabaseTransactions;

    public function test_open_tickets_include_stories_created_by_every_member()
    {
        $customer = Customer::factory()->create();
        $mainContact = User::factory()->create([
            'roles' => [UserRole::Customer],
            'customer_id' => $customer->id,
        ]);
        $colleague = User::factory()->create([
            'roles' => [UserRole::Customer],
            'customer_id' => $customer->id,
        ]);
        $customer->associated_user_id = $mainContact->id;
        $customer->saveQuietly();

        $fromMainContact = Story::factory()->create([
            'creator_id' => $mainContact->id,
            'status' => StoryStatus::New,
        ]);
        $fromColleague = Story::factory()->create([
            'creator_id' => $colleague->id,
            'status' => StoryStatus::New,
        ]);

        $ids = $customer->fresh()->openTickets()->pluck('stories.id')->all();

        $this->assertContains($fromMainContact->id, $ids);
        $this->assertContains($fromColleague->id, $ids);
    }

    public function test_open_tickets_is_empty_for_a_customer_without_members()
    {
        $customer = Customer::factory()->create(['associated_user_id' => null]);
        $outsider = User::factory()->create(['customer_id' => null]);
        Story::factory()->create([
            'creator_id' => $outsider->id,
            'status' => StoryStatus::New,
        ]);

        $this->assertSame([], $customer->openTickets()->pluck('stories.id')->all());
    }

    public function test_open_tickets_excludes_done_stories()
    {
        $customer = Customer::factory()->create();
        $member = User::factory()->create([
            'roles' => [UserRole::Customer],
            'customer_id' => $customer->id,
        ]);
        $done = Story::factory()->create([
            'creator_id' => $member->id,
            'status' => StoryStatus::Done,
        ]);

        $this->assertNotContains($done->id, $customer->fresh()->openTickets()->pluck('stories.id')->all());
    }
}
