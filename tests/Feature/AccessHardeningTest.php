<?php

namespace Tests\Feature;

use App\Models\Desk;
use App\Models\InventoryItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AccessHardeningTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_is_rate_limited(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/auth/login', ['email' => 'missing@example.test', 'password' => 'invalid'])->assertUnprocessable();
        }
        $this->postJson('/api/auth/login', ['email' => 'missing@example.test', 'password' => 'invalid'])->assertTooManyRequests();
    }

    public function test_quote_changes_invalidate_approval(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'ADMIN']));
        $id = $this->postJson('/api/tickets', ['customer_name' => 'Test', 'customer_phone' => '123456789', 'brand' => 'Apple', 'model' => '13', 'reported_issue' => 'Broken', 'repair_type' => 'standard'])->assertCreated()->json('ticket.id');
        $this->putJson("/api/tickets/$id/status", ['status' => 'awaiting_customer_approval'])->assertOk();
        $this->putJson("/api/tickets/$id/status", ['approved' => true])->assertOk();
        $this->putJson("/api/tickets/$id/status", ['estimated_cost' => 200])->assertOk()->assertJsonPath('approved_at', null);
        $this->putJson("/api/tickets/$id/status", ['approved' => true])->assertOk();
        $p = InventoryItem::create(['name' => 'Part', 'sku' => 'P1', 'category' => 'Repair', 'stock_quantity' => 2, 'unit_cost' => 10, 'price_syp' => 10, 'price_usd' => 10]);
        $this->assertSame(2, $p->fresh()->stock_quantity);
    }

    public function test_technician_only_sees_own_desk_and_cannot_manage_settings(): void
    {
        $a = Desk::create(['name' => 'A']);
        Desk::create(['name' => 'B']);
        Sanctum::actingAs(User::factory()->create(['role' => 'TECHNICIAN_DESK', 'desk_id' => $a->id]));
        $this->getJson('/api/desks')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $a->id);
        $this->getJson('/api/settings')->assertForbidden();
        $this->putJson('/api/settings', ['name' => 'Hijacked'])->assertForbidden();
    }

    public function test_admin_can_manage_staff_and_cannot_double_assign_desk(): void
    {
        $admin = User::factory()->create(['role' => 'ADMIN']);
        Sanctum::actingAs($admin);
        $desk = Desk::create(['name' => 'A']);
        $v = ['name' => 'Technician', 'email' => 'tech@example.test', 'password' => 'long-test-password', 'role' => 'TECHNICIAN_DESK', 'desk_id' => $desk->id];
        $id = $this->postJson('/api/users', $v)->assertCreated()->json('id');
        $this->postJson('/api/users', array_replace($v, ['email' => 'other@example.test']))->assertConflict();
        $this->deleteJson('/api/users/'.$id)->assertNoContent();
        $this->getJson('/api/staff?type=former')->assertOk()->assertJsonCount(1, 'data');
        $this->deleteJson('/api/users/'.$admin->id)->assertUnprocessable();
    }
}
