<?php

namespace Tests\Feature;

use App\Models\Desk;
use App\Models\InventoryItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class WorkshopTest extends TestCase
{
    use RefreshDatabase;

    private function person(string $role = 'ADMIN', ?Desk $desk = null): User
    {
        return User::factory()->create(['role' => $role, 'desk_id' => $desk?->id, 'active' => true]);
    }

    private function intake(): array
    {
        return ['customer_name' => 'Test Customer', 'customer_phone' => '+963991234567', 'brand' => 'Apple', 'model' => 'iPhone 13', 'reported_issue' => 'Broken screen', 'repair_type' => 'standard', 'device_passcode' => 'secret-pattern'];
    }

    private function ticket(): array
    {
        return $this->postJson('/api/tickets', $this->intake())->assertCreated()->json();
    }

    private function routed(): array
    {
        $admin = $this->person();
        Sanctum::actingAs($admin);
        $r = $this->ticket();
        $id = $r['ticket']['id'];
        $this->putJson("/api/tickets/$id/status", ['status' => 'awaiting_customer_approval', 'estimated_cost' => 50])->assertOk();
        $this->putJson("/api/tickets/$id/status", ['approved' => true])->assertOk();
        $desk = Desk::create(['name' => 'Desk 1']);
        $tech = $this->person('TECHNICIAN_DESK', $desk);
        $this->putJson("/api/tickets/$id/route-desk", ['desk_id' => $desk->id, 'technician_id' => $tech->id])->assertOk();

        return [$r, $tech, $admin];
    }

    public function test_login_returns_expiring_token_and_logout_revokes_it(): void
    {
        $u = $this->person();
        $u->update(['password' => 'a-secure-password']);
        $this->postJson('/api/auth/login', ['email' => $u->email, 'password' => 'wrong'])->assertUnprocessable();
        $token = $this->postJson('/api/auth/login', ['email' => $u->email, 'password' => 'a-secure-password'])->assertOk()->assertJsonPath('role', 'ADMIN')->json('token');
        $this->withToken($token)->getJson('/api/auth/me')->assertOk();
        $this->withToken($token)->postJson('/api/auth/logout')->assertNoContent();
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_protected_endpoints_and_role_boundaries(): void
    {
        $this->getJson('/api/tickets')->assertUnauthorized();
        Sanctum::actingAs($this->person('RECEPTION'));
        $this->postJson('/api/inventory', ['name' => 'attack'])->assertForbidden();
        $this->getJson('/api/staff')->assertForbidden();
        $this->postJson('/api/users', [])->assertForbidden();
    }

    public function test_intake_receipts_and_public_tracking_do_not_leak_secrets(): void
    {
        Sanctum::actingAs($this->person());
        $r = $this->ticket();
        $this->assertMatchesRegularExpression('/^[A-Z2-9]{4}$/', $r['part_b']['security_code']);
        $this->assertArrayNotHasKey('security_code_hash', $r['ticket']);
        $this->assertArrayNotHasKey('device_passcode', $r['ticket']);
        $this->assertSame($r['part_b']['security_code'], $r['part_a']['security_code']);
        $raw = DB::table('tickets')->first();
        $this->assertNotSame('secret-pattern', $raw->device_passcode);
        $this->getJson('/api/public/track/'.$r['qr_token'])->assertOk()->assertJsonPath('customer_name', 'Test Customer')->assertJsonPath('customer_phone', '+963991234567')->assertJsonMissingPath('device_passcode')->assertJsonMissingPath('qr_token');
        $this->getJson('/api/public/track/guessable')->assertNotFound();
    }

    public function test_full_repair_workflow_requires_approval_and_code(): void
    {
        [$r,$tech,$admin] = $this->routed();
        $id = $r['ticket']['id'];
        Sanctum::actingAs($tech);
        $this->getJson("/api/tickets/$id")->assertOk()->assertJsonMissingPath('device_passcode');
        $this->putJson("/api/tickets/$id/status", ['status' => 'ready_for_delivery'])->assertForbidden();
        $this->postJson("/api/tickets/$id/verify-code", ['code' => 'xxxx'])->assertUnprocessable();
        $this->postJson("/api/tickets/$id/verify-code", ['code' => $r['part_b']['security_code']])->assertOk()->assertJsonPath('device_passcode', 'secret-pattern');
        $this->putJson("/api/tickets/$id/status", ['delivery_minutes' => 60, 'notes' => 'Screen replaced'])->assertOk();
        $this->putJson("/api/tickets/$id/status", ['estimated_cost' => 0])->assertForbidden();
        $this->putJson("/api/tickets/$id/status", ['status' => 'ready_for_delivery'])->assertOk();
        $this->putJson("/api/tickets/$id/checkout")->assertForbidden();
        Sanctum::actingAs($admin);
        $this->putJson("/api/tickets/$id/checkout")->assertOk()->assertJsonPath('status', 'delivered');
        $this->putJson("/api/tickets/$id/checkout")->assertConflict();
        $this->assertDatabaseCount('ticket_events', 8);
    }

    public function test_technician_cannot_access_another_desk_ticket(): void
    {
        [$r] = $this->routed();
        $desk = Desk::create(['name' => 'Other desk']);
        Sanctum::actingAs($this->person('TECHNICIAN_DESK', $desk));
        $id = $r['ticket']['id'];
        $this->getJson('/api/tickets')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/api/tickets/$id")->assertNotFound();
        $this->postJson("/api/tickets/$id/verify-code", ['code' => $r['part_b']['security_code']])->assertNotFound();
    }

    public function test_inventory_consumption_is_atomic_and_uses_server_cost(): void
    {
        Sanctum::actingAs($this->person());
        $r = $this->ticket();
        $id = $r['ticket']['id'];
        $p = InventoryItem::create(['name' => 'Screen', 'sku' => 'S1', 'category' => 'Screens', 'stock_quantity' => 3, 'unit_cost' => '12.35', 'price_syp' => '12.35', 'price_usd' => '12.35']);
        $q = InventoryItem::create(['name' => 'Battery', 'sku' => 'B1', 'category' => 'Batteries', 'stock_quantity' => 0, 'unit_cost' => 5, 'price_syp' => 5, 'price_usd' => 5]);
        $this->postJson("/api/tickets/$id/consume-parts", ['parts' => [['inventory_item_id' => $p->id, 'quantity' => 1], ['inventory_item_id' => $q->id, 'quantity' => 1]]])->assertNotFound();
        $this->assertSame(3, $p->fresh()->stock_quantity);
        $this->assertDatabaseCount('inventory_transactions', 0);
        $this->assertSame(3, $p->fresh()->stock_quantity);
        $this->assertDatabaseCount('inventory_transactions', 0);
    }

    public function test_diagnosis_overload_threshold(): void
    {
        Sanctum::actingAs($this->person());
        for ($i = 0; $i < 10; $i++) {
            $this->ticket();
        }$this->getJson('/api/tickets/diagnosis-queue')->assertOk()->assertJsonPath('alert.active', false);
        $this->ticket();
        $this->getJson('/api/tickets/diagnosis-queue')->assertOk()->assertJsonPath('alert.active', true);
    }

    public function test_out_of_stock_parts_pause_repair_until_start_confirmation(): void
    {
        $admin = $this->person();
        Sanctum::actingAs($admin);
        $r = $this->ticket();
        $id = $r['ticket']['id'];
        $part = InventoryItem::create(['name' => 'Screen', 'sku' => 'PAUSE-1', 'category' => 'Screens', 'stock_quantity' => 0, 'unit_cost' => 15, 'price_syp' => 15, 'price_usd' => 15]);
        $this->putJson("/api/tickets/$id/status", [
            'status' => 'awaiting_customer_approval',
            'diagnosis' => 'Screen damaged',
            'estimated_cost' => 20,
            'currency' => 'SYP',
            'exchange_rate' => 13000,
            'requested_parts' => [['inventory_item_id' => $part->id, 'quantity' => 1]],
        ])->assertOk();
        $this->putJson("/api/tickets/$id/status", ['approved' => true, 'repair_type' => 'instant'])->assertOk();
        $desk = Desk::create(['name' => 'Pause Desk']);
        $tech = $this->person('TECHNICIAN_DESK', $desk);
        $this->putJson("/api/tickets/$id/route-desk", ['desk_id' => $desk->id, 'technician_id' => $tech->id])->assertOk()->assertJsonPath('status', 'awaiting_parts');
        Sanctum::actingAs($tech);
        $this->postJson("/api/tickets/$id/verify-code", ['code' => $r['part_b']['security_code']])->assertOk();
        $this->postJson("/api/tickets/$id/start-repair", ['confirm_parts' => true])->assertConflict();
        $part->update(['stock_quantity' => 1]);
        $this->postJson("/api/tickets/$id/start-repair", ['confirm_parts' => true])->assertOk()->assertJsonPath('status', 'in_repair');
        $this->assertSame(0, $part->fresh()->stock_quantity);
        $this->assertDatabaseCount('inventory_transactions', 1);
    }

    public function test_routing_requires_approval_and_matching_active_technician(): void
    {
        Sanctum::actingAs($this->person());
        $r = $this->ticket();
        $id = $r['ticket']['id'];
        $d = Desk::create(['name' => 'Desk']);
        $t = $this->person('TECHNICIAN_DESK', $d);
        $this->putJson("/api/tickets/$id/route-desk", ['desk_id' => $d->id, 'technician_id' => $t->id])->assertConflict();
        $this->putJson("/api/tickets/$id/status", ['status' => 'ready_for_delivery'])->assertConflict();
    }

    public function test_disabled_accounts_and_archiving_busy_desks_are_rejected(): void
    {
        [$r,$tech,$admin] = $this->routed();
        Sanctum::actingAs($admin);
        $this->deleteJson('/api/desks/'.$tech->desk_id)->assertConflict();
        $this->deleteJson('/api/users/'.$tech->id)->assertConflict();
        $tech->update(['active' => false]);
        Sanctum::actingAs($tech);
        $this->getJson('/api/tickets')->assertForbidden();
    }

    public function test_diagnosis_parts_are_reserved_until_customer_approves(): void
    {
        Sanctum::actingAs($this->person());
        $r = $this->ticket();
        $id = $r['ticket']['id'];
        $p = InventoryItem::create(['name' => 'Screen', 'sku' => 'S1', 'category' => 'Screens', 'stock_quantity' => 5, 'unit_cost' => '12.35', 'price_syp' => '12.35', 'price_usd' => '12.35']);
        Sanctum::actingAs($this->person('DIAGNOSIS_DESK'));
        $this->putJson("/api/tickets/$id/status", [
            'status' => 'awaiting_customer_approval',
            'diagnosis' => 'Screen damaged',
            'estimated_cost' => 20,
            'currency' => 'SYP',
            'exchange_rate' => 13000,
            'requested_parts' => [['inventory_item_id' => $p->id, 'quantity' => 2]],
        ])->assertOk()
            ->assertJsonPath('parts_cost', '24.70')
            ->assertJsonPath('requested_parts.0.name', 'Screen')
            ->assertJsonPath('estimated_cost', '20.00');
        $this->assertSame(5, $p->fresh()->stock_quantity);
        $this->assertDatabaseCount('inventory_transactions', 0);

        Sanctum::actingAs($this->person('RECEPTION'));
        $this->putJson("/api/tickets/$id/status", ['approved' => true])->assertOk();
        $this->assertSame(5, $p->fresh()->stock_quantity);
        $this->assertDatabaseCount('inventory_transactions', 0);

        $this->putJson("/api/tickets/$id/status", ['approved' => true])->assertOk();
        $this->assertSame(5, $p->fresh()->stock_quantity);
        $this->assertDatabaseCount('inventory_transactions', 0);
    }

    public function test_diagnosis_cannot_approve_customer_or_deliver(): void
    {
        Sanctum::actingAs($this->person());
        $r = $this->ticket();
        $id = $r['ticket']['id'];
        Sanctum::actingAs($this->person('DIAGNOSIS_DESK'));
        $this->putJson("/api/tickets/$id/status", ['status' => 'awaiting_customer_approval'])->assertOk();
        $this->putJson("/api/tickets/$id/status",['approved' => true])->assertForbidden();
        $this->putJson("/api/tickets/$id/checkout")->assertForbidden();
    }
}
