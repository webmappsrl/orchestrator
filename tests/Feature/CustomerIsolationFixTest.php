<?php

namespace Tests\Feature;

use App\Enums\StoryStatus;
use App\Enums\UserRole;
use App\Jobs\SendStatusUpdateMailJob;
use App\Models\Customer;
use App\Models\Story;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Tests\TestCase;

/**
 * Correzioni emerse dalla review di oc:9187 su notifiche e isolamento.
 */
class CustomerIsolationFixTest extends TestCase
{
    use DatabaseTransactions;

    private Customer $customer;

    private User $member;

    private User $colleague;

    private User $developer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->customer = Customer::factory()->create();
        $this->member = User::factory()->create(['roles' => [UserRole::Customer], 'customer_id' => $this->customer->id]);
        $this->colleague = User::factory()->create(['roles' => [UserRole::Customer], 'customer_id' => $this->customer->id]);
        $this->developer = User::factory()->create(['roles' => [UserRole::Developer], 'customer_id' => null]);
    }

    public function test_a_status_mail_addressed_to_a_developer_does_not_reach_the_customer()
    {
        Bus::fake();
        $story = Story::factory()->create([
            'creator_id' => $this->member->id,
            'user_id' => $this->developer->id,
        ]);

        $story->sendStatusUpdatedEmail($story, $this->developer->id);

        Bus::assertDispatchedTimes(SendStatusUpdateMailJob::class, 1);
    }

    public function test_a_status_mail_addressed_to_the_customer_reaches_every_user_of_the_customer()
    {
        Bus::fake();
        $story = Story::factory()->create(['creator_id' => $this->member->id]);

        $story->sendStatusUpdatedEmail($story, $this->member->id);

        Bus::assertDispatchedTimes(SendStatusUpdateMailJob::class, 2);
    }

    public function test_a_customer_user_does_not_read_the_stories_of_another_customer_from_any_resource()
    {
        $otherCustomer = Customer::factory()->create();
        $stranger = User::factory()->create(['roles' => [UserRole::Customer], 'customer_id' => $otherCustomer->id]);
        $foreign = Story::factory()->create(['creator_id' => $stranger->id, 'status' => StoryStatus::New]);
        $own = Story::factory()->create(['creator_id' => $this->member->id, 'status' => StoryStatus::New]);

        $this->actingAs($this->member);

        $ids = Story::query()->pluck('id')->all();

        $this->assertContains($own->id, $ids);
        $this->assertNotContains($foreign->id, $ids, 'Nessuna query deve esporre i ticket di un altro cliente.');
    }

    public function test_a_developer_keeps_reading_every_story()
    {
        $foreign = Story::factory()->create(['creator_id' => $this->member->id, 'status' => StoryStatus::New]);

        $this->actingAs($this->developer);

        $this->assertContains($foreign->id, Story::query()->pluck('id')->all());
    }

    public function test_queries_without_an_authenticated_user_are_not_filtered()
    {
        $story = Story::factory()->create(['creator_id' => $this->member->id, 'status' => StoryStatus::New]);

        $this->assertContains(
            $story->id,
            Story::query()->pluck('id')->all(),
            'I job in coda girano senza sessione e devono vedere tutto.'
        );
    }
}
