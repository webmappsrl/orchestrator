<?php

namespace Tests\Feature;

use App\Enums\StoryStatus;
use App\Enums\UserRole;
use App\Models\Customer;
use App\Models\Story;
use App\Models\User;
use App\Nova\ArchivedStoryShowedByCustomer;
use App\Nova\StoryShowedByCustomer;
use App\Policies\StoryPolicy;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Nova\Http\Requests\NovaRequest;
use Tests\TestCase;

/**
 * Visibilità dei ticket fra utenti dello stesso cliente (oc:9187, R2 e R11).
 */
class CustomerStoryVisibilityTest extends TestCase
{
    use DatabaseTransactions;

    private Customer $customer;
    private Customer $otherCustomer;
    private User $member;
    private User $colleague;
    private User $stranger;
    private Story $colleagueStory;
    private Story $strangerStory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->customer = Customer::factory()->create();
        $this->otherCustomer = Customer::factory()->create();

        $this->member = User::factory()->create([
            'roles' => [UserRole::Customer],
            'customer_id' => $this->customer->id,
        ]);
        $this->colleague = User::factory()->create([
            'roles' => [UserRole::Customer],
            'customer_id' => $this->customer->id,
        ]);
        $this->stranger = User::factory()->create([
            'roles' => [UserRole::Customer],
            'customer_id' => $this->otherCustomer->id,
        ]);

        $this->colleagueStory = Story::factory()->create([
            'creator_id' => $this->colleague->id,
            'status' => StoryStatus::New,
        ]);
        $this->strangerStory = Story::factory()->create([
            'creator_id' => $this->stranger->id,
            'status' => StoryStatus::New,
        ]);
    }

    private function requestAs(User $user): NovaRequest
    {
        $request = NovaRequest::create('/');
        $request->setUserResolver(fn () => $user);

        return $request;
    }

    public function test_a_customer_user_sees_tickets_opened_by_another_user_of_the_same_customer()
    {
        $ids = StoryShowedByCustomer::indexQuery($this->requestAs($this->member), Story::query())
            ->pluck('id')->all();

        $this->assertContains($this->colleagueStory->id, $ids);
    }

    public function test_a_customer_user_does_not_see_tickets_of_another_customer()
    {
        $ids = StoryShowedByCustomer::indexQuery($this->requestAs($this->member), Story::query())
            ->pluck('id')->all();

        $this->assertNotContains($this->strangerStory->id, $ids);
    }

    public function test_a_customer_user_without_customer_sees_only_their_own()
    {
        $orphan = User::factory()->create([
            'roles' => [UserRole::Customer],
            'customer_id' => null,
        ]);
        $own = Story::factory()->create([
            'creator_id' => $orphan->id,
            'status' => StoryStatus::New,
        ]);

        $ids = StoryShowedByCustomer::indexQuery($this->requestAs($orphan), Story::query())
            ->pluck('id')->all();

        $this->assertSame([$own->id], $ids);
    }

    public function test_a_customer_user_without_customer_can_update_their_own_story()
    {
        $orphan = User::factory()->create([
            'roles' => [UserRole::Customer],
            'customer_id' => null,
        ]);
        $own = Story::factory()->create([
            'creator_id' => $orphan->id,
            'status' => StoryStatus::New,
        ]);

        $this->assertTrue((new StoryPolicy())->update($orphan, $own));
    }

    public function test_archived_list_applies_the_same_rule()
    {
        $archived = Story::factory()->create([
            'creator_id' => $this->colleague->id,
            'status' => StoryStatus::Done,
        ]);
        $otherArchived = Story::factory()->create([
            'creator_id' => $this->stranger->id,
            'status' => StoryStatus::Done,
        ]);

        $ids = ArchivedStoryShowedByCustomer::indexQuery($this->requestAs($this->member), Story::query())
            ->pluck('id')->all();

        $this->assertContains($archived->id, $ids);
        $this->assertNotContains($otherArchived->id, $ids);
    }

    public function test_a_developer_without_customer_keeps_seeing_every_archived_story()
    {
        $developer = User::factory()->create([
            'roles' => [UserRole::Developer],
            'customer_id' => null,
        ]);
        $own = Story::factory()->create([
            'creator_id' => $developer->id,
            'status' => StoryStatus::Done,
        ]);

        $ids = ArchivedStoryShowedByCustomer::indexQuery($this->requestAs($developer), Story::query())
            ->pluck('id')->all();

        $this->assertContains($own->id, $ids);
    }

    public function test_a_customer_user_cannot_view_a_story_of_another_customer()
    {
        $policy = new StoryPolicy();

        $this->assertTrue($policy->view($this->member, $this->colleagueStory));
        $this->assertFalse($policy->view($this->member, $this->strangerStory));
    }

    public function test_a_customer_user_cannot_update_a_story_of_another_customer()
    {
        $policy = new StoryPolicy();

        $this->assertTrue($policy->update($this->member, $this->colleagueStory));
        $this->assertFalse($policy->update($this->member, $this->strangerStory));
    }

    public function test_a_developer_can_view_and_update_any_story()
    {
        $developer = User::factory()->create(['roles' => [UserRole::Developer]]);
        $policy = new StoryPolicy();

        $this->assertTrue($policy->view($developer, $this->strangerStory));
        $this->assertTrue($policy->update($developer, $this->strangerStory));
    }
}
