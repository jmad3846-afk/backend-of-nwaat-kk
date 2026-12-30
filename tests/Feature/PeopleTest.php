<?php

namespace Tests\Feature;

use App\Models\InventoryItem;
use App\Models\Person;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PeopleTest extends TestCase
{
    use RefreshDatabase;

    private function staff(string $role = 'ADMIN'): User
    {
        $u = User::factory()->create(['role' => $role, 'active' => true]);
        Sanctum::actingAs($u);

        return $u;
    }

    private function person(string $name, string $type): Person
    {
        return Person::create(['name' => $name, 'phone' => '+963 999 111 222', 'type' => $type]);
    }

    private function item(): InventoryItem
    {
        return InventoryItem::create([
            'name' => 'Screen', 'sku' => 'SCR-1', 'category' => 'Parts',
            'stock_quantity' => 10, 'minimum_warning_limit' => 1,
            'unit_cost' => 5, 'price_syp' => 5, 'price_usd' => 5, 'sale_price' => 10, 'active' => true,
        ]);
    }

    public function test_phone_is_required_when_creating_a_person(): void
    {
        $this->staff('RECEPTION');
        $this->postJson('/api/people', ['name' => 'Ali', 'type' => 'customer'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('phone');
        $this->postJson('/api/people', ['name' => 'Ali', 'phone' => '', 'type' => 'customer'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('phone');

        $this->postJson('/api/people', ['name' => 'Ali', 'phone' => '+963 999 123 456', 'type' => 'both'])
            ->assertCreated()
            ->assertJsonPath('type', 'both')
            ->assertJsonPath('name', 'Ali');
    }

    public function test_invoices_link_to_people_and_statement_totals_them(): void
    {
        $this->staff('RECEPTION');
        $item = $this->item();
        $both = $this->person('Both Trading', 'both');

        $this->postJson('/api/accounting/invoices/sale', [
            'person_id' => $both->id,
            'currency' => 'USD',
            'exchange_rate' => 1,
            'items' => [['inventory_item_id' => $item->id, 'quantity' => 2, 'unit_price' => 10, 'sale_price' => 10]],
        ])->assertCreated()
            ->assertJsonPath('person_id', $both->id)
            ->assertJsonPath('counterparty_name', 'Both Trading');

        $this->postJson('/api/accounting/invoices/purchase', [
            'person_id' => $both->id,
            'currency' => 'USD',
            'exchange_rate' => 1,
            'items' => [['inventory_item_id' => $item->id, 'quantity' => 1, 'unit_price' => 4, 'sale_price' => 12]],
        ])->assertCreated();

        $statement = $this->getJson("/api/people/{$both->id}")->assertOk();
        $this->assertSame(2, $statement->json('summary.invoice_count'));
        $this->assertEquals(20, $statement->json('summary.sales_usd'));
        $this->assertEquals(4, $statement->json('summary.purchases_usd'));
        $this->assertEquals(16, $statement->json('summary.balance_usd'));
        $this->assertSame(['sale', 'purchase'], array_column($statement->json('invoices'), 'type'));
        $this->assertEquals([20, 16], array_column($statement->json('invoices'), 'running_balance_usd'));
    }

    public function test_invoice_rejects_a_person_of_the_wrong_type(): void
    {
        $this->staff('RECEPTION');
        $item = $this->item();
        $customer = $this->person('Customer', 'customer');
        $supplier = $this->person('Supplier', 'supplier');

        $payload = fn (Person $person) => [
            'person_id' => $person->id,
            'currency' => 'USD',
            'exchange_rate' => 1,
            'items' => [['inventory_item_id' => $item->id, 'quantity' => 1, 'unit_price' => 5, 'sale_price' => 9]],
        ];

        $this->postJson('/api/accounting/invoices/purchase', $payload($customer))->assertUnprocessable();
        $this->postJson('/api/accounting/invoices/sale', $payload($supplier))->assertUnprocessable();
        $this->postJson('/api/accounting/invoices/sale', $payload($customer))->assertCreated();
    }

    public function test_people_list_filters_and_roles(): void
    {
        $this->staff('RECEPTION');
        $this->person('Walk-in Customer', 'customer');
        $this->person('Both Trading', 'both');
        $this->person('Parts Supplier', 'supplier');

        $customers = $this->getJson('/api/people?type=customer')->assertOk();
        $this->assertSame(['Both Trading', 'Walk-in Customer'], array_column($customers->json('data'), 'name'));
        $this->getJson('/api/people?search=Supplier')->assertOk()->assertJsonPath('data.0.name', 'Parts Supplier');

        $this->staff('TECHNICIAN_DESK');
        $this->getJson('/api/people')->assertForbidden();
    }
}
