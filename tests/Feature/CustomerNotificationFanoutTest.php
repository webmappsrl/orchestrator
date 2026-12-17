<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Jobs\SendStatusUpdateMailJob;
use App\Models\Customer;
use App\Models\Story;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Tests\TestCase;

/**
 * Le notifiche di un ticket raggiungono tutti gli utenti del cliente (oc:9187, R6).
 */
class CustomerNotificationFanoutTest extends TestCase
{
    use DatabaseTransactions;

    private Customer $customer;

    private User $member;

    private User $colleague;

    protected function setUp(): void
    {
        parent::setUp();

        $this->customer = Customer::factory()->create();
        $this->member = User::factory()->create([
            'roles' => [UserRole::Customer],
            'customer_id' => $this->customer->id,
        ]);
        $this->colleague = User::factory()->create([
            'roles' => [UserRole::Customer],
            'customer_id' => $this->customer->id,
        ]);
    }

    public function test_recipient_ids_include_every_user_of_the_customer()
    {
        $story = Story::factory()->create(['creator_id' => $this->member->id]);

        $ids = $story->notificationRecipientIds([$this->member->id]);

        $this->assertContains($this->member->id, $ids);
        $this->assertContains($this->colleague->id, $ids);
    }

    public function test_recipient_ids_exclude_the_sender()
    {
        $story = Story::factory()->create(['creator_id' => $this->member->id]);

        $ids = $story->notificationRecipientIds([$this->member->id], $this->colleague->id);

        $this->assertContains($this->member->id, $ids);
        $this->assertNotContains($this->colleague->id, $ids);
    }

    public function test_recipient_ids_do_not_grow_for_a_user_without_customer()
    {
        $developer = User::factory()->create([
            'roles' => [UserRole::Developer],
            'customer_id' => null,
        ]);
        $story = Story::factory()->create(['creator_id' => $developer->id]);

        $this->assertSame([$developer->id], $story->notificationRecipientIds([$developer->id]));
    }

    public function test_recipient_ids_contain_no_duplicates()
    {
        $story = Story::factory()->create(['creator_id' => $this->member->id]);

        $ids = $story->notificationRecipientIds([$this->member->id, $this->member->id, $this->colleague->id]);

        $this->assertSame(array_values(array_unique($ids)), array_values($ids));
    }

    public function test_status_update_mail_is_dispatched_for_every_user_of_the_customer()
    {
        Bus::fake();
        $story = Story::factory()->create(['creator_id' => $this->member->id]);

        $story->sendStatusUpdatedEmail($story, $this->member->id);

        Bus::assertDispatchedTimes(SendStatusUpdateMailJob::class, 2);
    }

    public function test_status_update_mail_is_dispatched_once_for_a_developer()
    {
        Bus::fake();
        $developer = User::factory()->create([
            'roles' => [UserRole::Developer],
            'customer_id' => null,
        ]);
        $story = Story::factory()->create(['creator_id' => $developer->id]);

        $story->sendStatusUpdatedEmail($story, $developer->id);

        Bus::assertDispatchedTimes(SendStatusUpdateMailJob::class, 1);
    }
}
