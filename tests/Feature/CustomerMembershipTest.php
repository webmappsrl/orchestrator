<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * Appartenenza di un utente a un cliente (oc:9187, R1).
 */
class CustomerMembershipTest extends TestCase
{
    use DatabaseTransactions;

    public function test_a_customer_has_many_members_and_a_user_belongs_to_one_customer()
    {
        $customer = Customer::factory()->create();
        $first = User::factory()->create(['customer_id' => $customer->id]);
        $second = User::factory()->create(['customer_id' => $customer->id]);

        $this->assertEqualsCanonicalizing([$first->id, $second->id], $customer->memberIds());
        $this->assertSame($customer->id, $first->customer->id);
    }

    public function test_member_ids_is_empty_for_a_customer_without_members()
    {
        $this->assertSame([], Customer::factory()->create()->memberIds());
    }

    public function test_a_user_without_customer_has_no_customer()
    {
        $this->assertNull(User::factory()->create()->customer);
    }
}
