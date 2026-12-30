<?php

namespace App\Http\Controllers;

use App\Enums\Role;
use App\Models\Desk;
use App\Models\InventoryItem;
use App\Models\Ticket;
use App\Models\User;
use App\Models\WorkshopSetting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class ManagementController extends Controller
{
    public function inventory()
    {
        return InventoryItem::where('active', true)->orderBy('name')->paginate(100);
    }

    private function partRules($id = null)
    {
        return ['name' => 'required|string|max:255', 'sku' => ['required', 'string', 'max:80', Rule::unique('inventory_items')->ignore($id)], 'category' => 'required|string|max:100', 'stock_quantity' => 'required|integer|min:0|max:10000000', 'minimum_warning_limit' => 'required|integer|min:0|max:10000000', 'unit_cost' => 'sometimes|numeric|min:0|max:999999999', 'price_syp' => 'required|numeric|min:0|max:999999999', 'price_usd' => 'required|numeric|min:0|max:999999999', 'sale_price' => 'sometimes|numeric|min:0|max:999999999'];
    }

    public function storePart(Request $r)
    {
        $v = $r->validate($this->partRules());
        $v['unit_cost'] ??= $v['price_syp'];
        $v['sale_price'] ??= $v['price_syp'];

        return response()->json(InventoryItem::create($v), 201);
    }

    public function updatePart(Request $r, int $id)
    {
        $v = $r->validate($this->partRules($id));
        $v['unit_cost'] ??= $v['price_syp'];

        return DB::transaction(function () use ($id, $v) {
            $settings = WorkshopSetting::firstOrCreate(['id' => 1], ['name' => 'Nwaat']);
            $p = InventoryItem::lockForUpdate()->findOrFail($id);
            abort_if($settings->inventory_locked_at && (int) $v['stock_quantity'] !== (int) $p->stock_quantity, 409, 'Inventory is approved. Use a purchase invoice to change quantities.');
            $p->update($v);

            return $p;
        }, 3);
    }

    public function deletePart(int $id)
    {
        InventoryItem::findOrFail($id)->update(['active' => false]);

        return response()->noContent();
    }

    public function desks(Request $r)
    {
        return Desk::when($r->user()->role === Role::ADMIN, fn ($q) => $q->with('activeTechnician:id,name,email,desk_id'))
            ->when($r->user()->role === Role::TECHNICIAN_DESK, fn ($q) => $q->where('id', $r->user()->desk_id))
            ->orderBy('name')
            ->paginate(100);
    }

    public function technicians()
    {
        return User::where('role', Role::TECHNICIAN_DESK->value)->where('active', true)->get(['id', 'name', 'desk_id']);
    }

    public function settings()
    {
        return WorkshopSetting::firstOrCreate(['id' => 1], ['name' => 'Nwaat']);
    }

    public function updateSettings(Request $r)
    {
        $v = $r->validate([
            'name' => 'required|string|max:255', 'phone' => 'nullable|string|max:30', 'address' => 'nullable|string|max:255', 'public_track_base_url' => 'nullable|url|max:500',
            'logo' => 'nullable|string|max:5000000', 'tracking_welcome_text' => 'nullable|string|max:5000',
            'tracking_footer_text' => 'nullable|string|max:5000', 'tracking_warranty_notes' => 'nullable|string|max:5000',
            'tracking_banner' => 'nullable|string|max:12000000', 'tracking_banner_enabled' => 'sometimes|boolean',
            'qr_logo_enabled' => 'sometimes|boolean', 'qr_logo_thermal' => 'sometimes|boolean',
        ]);

        return WorkshopSetting::updateOrCreate(['id' => 1], $v);
    }

    public function approveInventory()
    {
        $settings = WorkshopSetting::firstOrCreate(['id' => 1], ['name' => 'Nwaat']);
        $settings->update(['inventory_locked_at' => $settings->inventory_locked_at ?: now()]);

        return $settings;
    }

    public function rewards(Request $r)
    {
        $users = User::where('role', Role::TECHNICIAN_DESK->value)
            ->where('active', true)
            ->with('desk:id,name')
            ->orderBy('name')
            ->get()
            ->tap(function ($users) {
                $completedByTechnician = Ticket::query()
                    ->selectRaw('technician_id, COUNT(*) AS completed')
                    ->where('status', 'delivered')
                    ->whereIn('technician_id', $users->pluck('id'))
                    ->groupBy('technician_id')
                    ->pluck('completed', 'technician_id');

                $users->each(function (User $user) use ($completedByTechnician) {
                    $user->setAttribute('completed_repairs', (int) ($completedByTechnician[$user->id] ?? 0));
                });
            })
            ->map(function (User $u) {
                $completed = (int) $u->completed_repairs;
                $target = max(1, (int) ($u->reward_target ?: 10));

                return [
                    'id' => $u->id,
                    'name' => $u->name,
                    'email' => $u->email,
                    'desk_id' => $u->desk_id,
                    'desk_name' => $u->desk?->name,
                    'completed' => $completed,
                    'target' => $target,
                    'progress' => min(100, (int) round($completed / $target * 100)),
                    'remaining' => max(0, $target - $completed),
                    'close' => $completed < $target && ($target - $completed) <= max(1, (int) ceil($target * 0.2)),
                ];
            });

        if ($r->user()->role === Role::TECHNICIAN_DESK) {
            return $users->firstWhere('id', $r->user()->id) ?? abort(404);
        }

        return ['data' => $users->values()];
    }

    public function updateReward(Request $r, int $id)
    {
        $v = $r->validate(['target' => 'required|integer|min:1|max:1000000']);
        $u = User::where('role', Role::TECHNICIAN_DESK->value)->findOrFail($id);
        $u->update(['reward_target' => $v['target']]);

        return $this->rewards($r);
    }

    public function storeDesk(Request $r)
    {
        if (is_string($r->input('technician_email'))) {
            $r->merge(['technician_email' => strtolower(trim($r->input('technician_email')))]);
        }
        $v = $r->validate([
            'name' => ['required', 'string', 'max:255', Rule::unique('desks')],
            'active' => ['sometimes', 'boolean'],
            'technician_name' => ['required', 'string', 'max:255'],
            'technician_email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')],
            'technician_password' => ['required', 'string', 'min:12', 'max:255'],
        ]);

        return response()->json(DB::transaction(function () use ($v) {
            $desk = Desk::create([
                'name' => $v['name'],
                'active' => $v['active'] ?? true,
            ]);
            $desk->technicians()->create([
                'name' => $v['technician_name'],
                'email' => $v['technician_email'],
                'password' => $v['technician_password'],
                'role' => Role::TECHNICIAN_DESK,
                'active' => $desk->active,
            ]);

            return $desk->load('activeTechnician:id,name,email,desk_id');
        }, 3), 201);
    }

    public function updateDesk(Request $r, int $id)
    {
        $desk = Desk::with('technicians')->findOrFail($id);
        $deskTechnicians = $desk->technicians->where('role', Role::TECHNICIAN_DESK);
        $existingTechnician = $deskTechnicians->firstWhere('active', true)
            ?? $deskTechnicians->sortByDesc('id')->first();
        $emailUnique = Rule::unique('users', 'email');
        if ($existingTechnician) {
            $emailUnique->ignore($existingTechnician->id);
        }

        if (is_string($r->input('technician_email'))) {
            $r->merge(['technician_email' => strtolower(trim($r->input('technician_email')))]);
        }
        $v = $r->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255', Rule::unique('desks')->ignore($id)],
            'active' => ['sometimes', 'boolean'],
            'technician_name' => ['sometimes', 'required', 'string', 'max:255'],
            'technician_email' => [
                'sometimes',
                'required',
                'email',
                'max:255',
                $emailUnique,
            ],
            'technician_password' => ['sometimes', 'nullable', 'string', 'min:12', 'max:255'],
        ]);

        return DB::transaction(function () use ($id, $v, $existingTechnician) {
            $d = Desk::lockForUpdate()->findOrFail($id);
            if (($v['active'] ?? $d->active) === false) {
                abort_if(Ticket::where('desk_id', $id)->whereNotIn('status', ['delivered', 'cancelled'])->exists(), 409, 'Desk has open tickets.');
            }

            $d->fill(array_intersect_key($v, array_flip(['name', 'active'])));
            $technician = $d->technicians()
                ->where('role', Role::TECHNICIAN_DESK->value)
                ->where('active', true)
                ->lockForUpdate()
                ->first();
            $technicianInput = array_intersect_key($v, array_flip([
                'technician_name',
                'technician_email',
                'technician_password',
            ]));

            if ($technician) {
                $technician->fill([
                    'name' => $v['technician_name'] ?? $technician->name,
                    'email' => $v['technician_email'] ?? $technician->email,
                    ...(! empty($v['technician_password'])
                        ? ['password' => $v['technician_password']]
                        : []),
                ]);
                if (! $d->active) {
                    $technician->active = false;
                }
                $revokeTokens = $technician->isDirty(['active', 'email', 'password']);
                $technician->save();
                if ($revokeTokens) {
                    $technician->tokens()->delete();
                }
            } elseif ($technicianInput !== []) {
                $emailUnique = Rule::unique('users', 'email');
                if ($existingTechnician) {
                    $emailUnique->ignore($existingTechnician->id);
                }
                Validator::make($v, [
                    'technician_name' => ['required', 'string', 'max:255'],
                    'technician_email' => [
                        'required',
                        'email',
                        'max:255',
                        $emailUnique,
                    ],
                    'technician_password' => ['required', 'string', 'min:12', 'max:255'],
                ])->validate();

                if ($existingTechnician) {
                    $existingTechnician->fill([
                        'name' => $v['technician_name'],
                        'email' => $v['technician_email'],
                        'password' => $v['technician_password'],
                        'active' => $d->active,
                    ]);
                    $existingTechnician->save();
                    $existingTechnician->tokens()->delete();
                } else {
                    $technician = $d->technicians()->create([
                        'name' => $v['technician_name'],
                        'email' => $v['technician_email'],
                        'password' => $v['technician_password'],
                        'role' => Role::TECHNICIAN_DESK,
                        'active' => $d->active,
                    ]);
                }
            }

            $d->save();

            return $d->load('activeTechnician:id,name,email,desk_id');
        }, 3);
    }

    public function deleteDesk(Request $r, int $id)
    {
        $this->updateDesk($r->merge(['active' => false]), $id);

        return response()->noContent();
    }

    public function staff(Request $r)
    {
        $v = $r->validate(['type' => 'sometimes|in:current,former']);

        return User::where('active', ($v['type'] ?? 'current') === 'current')->orderBy('name')->paginate(100);
    }

    private function userRules($id = null)
    {
        return ['name' => ($id ? 'sometimes' : 'required').'|string|max:255', 'email' => [$id ? 'sometimes' : 'required', 'email', 'max:255', Rule::unique('users')->ignore($id)], 'password' => [$id ? 'sometimes' : 'required', 'string', 'min:12', 'max:255'], 'role' => [$id ? 'sometimes' : 'required', Rule::enum(Role::class)], 'desk_id' => 'nullable|integer|exists:desks,id', 'active' => 'sometimes|boolean', 'phone' => 'nullable|string|max:30', 'specialty' => 'nullable|string|max:255'];
    }

    private function saveUser(Request $r, ?int $id)
    {
        $v = $r->validate($this->userRules($id));

        return DB::transaction(function () use ($v, $id, $r) {
            $u = $id ? User::lockForUpdate()->findOrFail($id) : new User;
            $u->fill($v);
            abort_if($id === $r->user()->id && (! $u->active || $u->role !== Role::ADMIN), 422, 'Cannot disable your administrator account.');
            if ($u->role === Role::TECHNICIAN_DESK) {
                $d = Desk::lockForUpdate()->find($u->desk_id);
                abort_unless($d?->active, 422, 'Active desk required.');
                abort_if(User::where('desk_id', $d->id)->where('active', true)->when($id, fn ($q) => $q->where('id', '!=', $id))->exists(), 409, 'Desk already has an active technician.');
            } else {
                $u->desk_id = null;
            }
            if ($id && ($u->isDirty('active') || $u->isDirty('desk_id') || $u->isDirty('role'))) {
                abort_if(Ticket::where('technician_id', $id)->whereNotIn('status', ['delivered', 'cancelled'])->exists(), 409, 'Resolve open tickets before archiving or reassigning staff.');
            }
            $revoke = $id && $u->isDirty(['active', 'role', 'desk_id', 'password']);
            $u->save();
            if ($revoke) {
                $u->tokens()->delete();
            }

            return $u;
        }, 3);
    }

    public function storeUser(Request $r)
    {
        return response()->json($this->saveUser($r, null), 201);
    }

    public function updateUser(Request $r, int $id)
    {
        return $this->saveUser($r, $id);
    }

    public function deleteUser(Request $r, int $id)
    {
        $r->merge(['active' => false]);
        $this->saveUser($r, $id);

        return response()->noContent();
    }
}
