<?php

namespace Tests\Feature;

use App\Models\Desk;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DeskManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_creates_and_updates_a_desk_and_its_technician_atomically(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'ADMIN']));

        $this->postJson('/api/desks', [
            'name' => 'Desk 1',
            'technician_name' => 'Technician One',
            'technician_email' => 'TECHNICIAN@example.test',
            'technician_password' => 'initial-secure-password',
        ])->assertCreated()
            ->assertJsonPath('name', 'Desk 1')
            ->assertJsonPath('active_technician.name', 'Technician One')
            ->assertJsonPath('active_technician.email', 'technician@example.test');

        $desk = Desk::where('name', 'Desk 1')->firstOrFail();
        $technician = User::where('email', 'technician@example.test')->firstOrFail();
        $this->assertSame($desk->id, $technician->desk_id);
        $this->assertSame('TECHNICIAN_DESK', $technician->role->value);
        $this->assertTrue(Hash::check('initial-secure-password', $technician->password));

        $token = $technician->createToken('test')->plainTextToken;
        $this->putJson("/api/desks/{$desk->id}", [
            'name' => 'Repair Desk',
            'technician_name' => 'Updated Technician',
            'technician_email' => 'UPDATED@example.test',
            'technician_password' => 'replacement-secure-password',
        ])->assertOk()
            ->assertJsonPath('name', 'Repair Desk')
            ->assertJsonPath('active_technician.email', 'updated@example.test');

        $technician->refresh();
        $this->assertSame('Updated Technician', $technician->name);
        $this->assertTrue(Hash::check('replacement-secure-password', $technician->password));
        $this->assertDatabaseMissing('personal_access_tokens', [
            'tokenable_id' => $technician->id,
            'token' => hash('sha256', $token),
        ]);

        $this->deleteJson("/api/desks/{$desk->id}")->assertNoContent();
        $this->assertFalse($desk->fresh()->active);
        $this->assertFalse($technician->fresh()->active);
    }

    public function test_desk_creation_requires_valid_technician_credentials_and_unique_email(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'ADMIN']));
        $payload = [
            'name' => 'Desk 1',
            'technician_name' => 'Technician One',
            'technician_email' => 'technician@example.test',
            'technician_password' => 'valid-secure-password',
        ];

        $this->postJson('/api/desks', array_diff_key($payload, ['technician_name' => true]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('technician_name');
        $this->postJson('/api/desks', array_replace($payload, [
            'technician_password' => 'short',
        ]))->assertUnprocessable()->assertJsonValidationErrors('technician_password');

        User::factory()->create(['email' => 'technician@example.test']);
        $this->postJson('/api/desks', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('technician_email');

        $this->assertDatabaseCount('desks', 0);
    }

    public function test_archiving_a_desk_archives_and_revokes_its_technician(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'ADMIN']));
        $this->postJson('/api/desks', [
            'name' => 'Desk 1',
            'technician_name' => 'Technician One',
            'technician_email' => 'technician@example.test',
            'technician_password' => 'valid-secure-password',
        ])->assertCreated();

        $desk = Desk::where('name', 'Desk 1')->firstOrFail();
        $technician = User::where('email', 'technician@example.test')->firstOrFail();
        $technician->createToken('test');

        $this->deleteJson("/api/desks/{$desk->id}")->assertNoContent();

        $this->assertDatabaseHas('users', [
            'id' => $technician->id,
            'desk_id' => $desk->id,
            'active' => false,
        ]);
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }
}
