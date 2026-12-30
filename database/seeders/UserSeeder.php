<?php

namespace Database\Seeders;

use App\Enums\Role;
use App\Models\Desk;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class UserSeeder extends Seeder
{
    public function run(): void
    {
        // One transaction prevents a malformed entry leaving a partially seeded team.
        DB::transaction(function (): void {
            foreach (config('seed_users.accounts', []) as $account) {
                if (blank($account['email'] ?? null)) {
                    continue;
                }

                $account['email'] = strtolower(trim($account['email']));
                Validator::make($account, [
                    'name' => ['required', 'string', 'max:255'],
                    'email' => ['required', 'email', 'max:255'],
                    'role' => ['required', Rule::enum(Role::class)],
                    'desk_name' => ['required_if:role,TECHNICIAN_DESK', 'nullable', 'string', 'max:255'],
                ])->validate();

                $existing = User::whereRaw('LOWER(email) = ?', [$account['email']])->lockForUpdate()->first();
                if ($existing) {
                    if ($existing->role->value !== $account['role']) {
                        throw ValidationException::withMessages([
                            'role' => "An account already exists for {$account['email']} with a different role. Use user management to change it.",
                        ]);
                    }

                    // Never reset passwords, reactivate archived staff, or move existing users.
                    continue;
                }

                Validator::make($account, [
                    'password' => ['required', 'string', 'min:12', 'max:255'],
                ])->validate();

                $desk = null;
                if ($account['role'] === Role::TECHNICIAN_DESK->value) {
                    $desk = Desk::firstOrCreate(['name' => $account['desk_name']], ['active' => true]);
                    $desk = Desk::lockForUpdate()->findOrFail($desk->id);
                    if (! $desk->active || User::where('desk_id', $desk->id)->where('active', true)->exists()) {
                        throw ValidationException::withMessages([
                            'desk_name' => "Desk {$desk->name} must be active and have no active technician.",
                        ]);
                    }
                }

                User::create([
                    'name' => $account['name'],
                    'email' => $account['email'],
                    'password' => $account['password'],
                    'role' => $account['role'],
                    'desk_id' => $desk?->id,
                    'active' => true,
                ]);
            }
        }, 3);
    }
}
