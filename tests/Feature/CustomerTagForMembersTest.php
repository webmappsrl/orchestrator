<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Customer;
use App\Models\Story;
use App\Models\Tag;
use App\Models\User;
use App\Services\TagService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * Il tag del cliente arriva sui ticket di tutti i suoi utenti (oc:9187, R4).
 */
class CustomerTagForMembersTest extends TestCase
{
    use DatabaseTransactions;

    private function customerWithTag(): Customer
    {
        $customer = Customer::factory()->create();
        $tag = Tag::factory()->create();
        $customer->tags()->save($tag);

        return $customer->fresh();
    }

    public function test_a_story_created_by_a_member_receives_the_customer_tag()
    {
        $customer = $this->customerWithTag();
        $member = User::factory()->create([
            'roles' => [UserRole::Customer],
            'customer_id' => $customer->id,
        ]);
        $story = Story::factory()->create(['creator_id' => $member->id]);

        app(TagService::class)->attachCustomerTagToStory($story);

        $this->assertContains(
            $customer->tags()->first()->id,
            $story->fresh()->tags()->pluck('tags.id')->all()
        );
    }

    public function test_a_story_created_by_a_user_without_customer_receives_no_customer_tag()
    {
        $this->customerWithTag();
        $outsider = User::factory()->create(['customer_id' => null]);
        $story = Story::factory()->create(['creator_id' => $outsider->id]);

        $customerTagId = Customer::whereNotNull('id')->first()->tags()->first()->id;

        app(TagService::class)->attachCustomerTagToStory($story);

        $this->assertNotContains($customerTagId, $story->fresh()->tags()->pluck('tags.id')->all());
    }

    public function test_align_tags_does_not_overwrite_the_associated_user_when_several_members_exist()
    {
        $customer = Customer::factory()->create();
        $mainContact = User::factory()->create([
            'roles' => [UserRole::Customer],
            'customer_id' => $customer->id,
            'email' => 'main-'.uniqid().'@example.test',
        ]);
        $customer->associated_user_id = $mainContact->id;
        $customer->email = $mainContact->email;
        $customer->saveQuietly();

        // Il collega ha un indirizzo diverso (users.email è unica), ma è l'indirizzo scritto
        // nel campo email del cliente: è la condizione che faceva riscrivere il referente.
        $colleague = User::factory()->create([
            'roles' => [UserRole::Customer],
            'customer_id' => $customer->id,
            'email' => 'colleague-'.uniqid().'@example.test',
        ]);
        $customer->email = $colleague->email;
        $customer->saveQuietly();

        $this->artisan('tags:align')->run();

        $this->assertSame(
            $mainContact->id,
            $customer->fresh()->associated_user_id,
            'Il referente principale non deve cambiare per via di un altro utente del cliente.'
        );
    }
}
