<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class UserSeederTest extends TestCase
{
    use RefreshDatabase;

    private function account(string $role, string $email): array
    {
        return ['name' => 'Test Account', 'email' => $email, 'password' => 'a-long-test-password', 'role' => $role, 'desk_name' => 'Desk 01'];
    }

    public function test_seeds_all_roles_and_a_technician_desk(): void
    {
        config(['seed_users.accounts' => array_map(fn ($role) => $this->account($role->value, strtolower($role->value).'@example.test'), Role::cases())]);
        $this->seed(DatabaseSeeder::class);
        $this->assertDatabaseCount('users', 4);
        $this->assertDatabaseCount('desks', 1);
        $tech = User::where('role', Role::TECHNICIAN_DESK->value)->firstOrFail();
        $this->assertSame('Desk 01', $tech->desk->name);
        $this->assertTrue(Hash::check('a-long-test-password', $tech->password));
        $this->assertTrue($tech->active);
    }

    public function test_reseeding_preserves_existing_password_and_archive_state(): void
    {
        $account = $this->account('RECEPTION', 'reception@example.test');
        config(['seed_users.accounts' => [$account]]);
        $this->seed(UserSeeder::class);
        $user = User::firstOrFail();
        $user->update(['active' => false]);
        $hash = $user->password;
        $account['password'] = null;
        config(['seed_users.accounts' => [$account]]);
        $this->seed(UserSeeder::class);
        $this->assertDatabaseCount('users', 1);
        $this->assertSame($hash, $user->fresh()->password);
        $this->assertFalse($user->fresh()->active);
    }

    public function test_invalid_password_rolls_back_the_entire_batch(): void
    {
        config(['seed_users.accounts' => [$this->account('ADMIN', 'admin@example.test'), array_replace($this->account('RECEPTION', 'reception@example.test'), ['password' => 'short'])]]);
        try {
            $this->seed(UserSeeder::class);
            $this->fail('Invalid password must reject the batch.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('password', $e->errors());
        }
        $this->assertDatabaseCount('users', 0);
    }

    public function test_cannot_seed_two_active_technicians_on_one_desk(): void
    {
        config(['seed_users.accounts' => [$this->account('TECHNICIAN_DESK', 'one@example.test'), $this->account('TECHNICIAN_DESK', 'two@example.test')]]);
        try {
            $this->seed(UserSeeder::class);
            $this->fail('Occupied desk must reject the batch.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('desk_name', $e->errors());
        }
        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('desks', 0);
    }

    public function test_skips_empty_emails_and_rejects_existing_role_changes(): void
    {
        config(['seed_users.accounts' => [array_replace($this->account('ADMIN', ''), ['password' => null])]]);
        $this->seed(UserSeeder::class);
        $this->assertDatabaseCount('users', 0);
        User::factory()->create(['email' => 'existing@example.test', 'role' => 'RECEPTION']);
        config(['seed_users.accounts' => [$this->account('ADMIN', 'existing@example.test')]]);
        $this->expectException(ValidationException::class);
        $this->seed(UserSeeder::class);
    }
}
