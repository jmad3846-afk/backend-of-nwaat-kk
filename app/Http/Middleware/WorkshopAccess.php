<?php

namespace App\Http\Middleware;

use App\Enums\Role;
use Closure;
use Illuminate\Http\Request;

class WorkshopAccess
{
    public function handle(Request $r, Closure $next, string ...$roles)
    {
        $u = $r->user();
        abort_unless($u && $u->active, 403, 'Account disabled.');
        abort_unless($u->role === Role::ADMIN || ! $roles || in_array($u->role->value, $roles, true), 403);
        if ($u->role === Role::TECHNICIAN_DESK) {
            abort_unless($u->desk && $u->desk->active, 403, 'No active desk assignment.');
        }

        return $next($r);
    }
}
