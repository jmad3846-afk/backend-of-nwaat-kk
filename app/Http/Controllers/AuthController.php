<?php

namespace App\Http\Controllers;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function login(Request $r)
    {
        $v = $r->validate(['email' => 'required|email|max:255', 'password' => 'required|string|max:255']);
        $u = User::where('email', $v['email'])->first();
        if (! $u || ! Hash::check($v['password'], $u->password) || ! $u->active) {
            throw ValidationException::withMessages(['email' => 'Invalid credentials.']);
        }if ($u->role === Role::TECHNICIAN_DESK) {
            abort_unless($u->desk?->active, 403, 'No active desk assignment.');
        }

return ['token' => $u->createToken('workshop', ['*'], now()->addHours(8))->plainTextToken, 'user' => $u, 'role' => $u->role->value, 'desk_id' => $u->desk_id];
    }

    public function me(Request $r)
    {
        return $r->user();
    }

    public function logout(Request $r)
    {
        $r->user()->currentAccessToken()?->delete();

        return response()->noContent();
    }
}
