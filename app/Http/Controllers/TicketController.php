<?php

namespace App\Http\Controllers;

use App\Enums\Role;
use App\Models\Desk;
use App\Models\AccountingInvoice;
use App\Models\CashTransaction;
use App\Models\Cashbox;
use App\Models\InventoryItem;
use App\Models\InventoryTransaction;
use App\Models\Person;
use App\Models\Ticket;
use App\Models\TicketEvent;
use App\Models\User;
use App\Models\WorkshopSetting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;

class TicketController extends Controller
{
    private function publicMediaUrl(?string $value): ?string
    {
        if (blank($value)) return null;
        if (preg_match('/^(data:|https?:\\/\\/)/i', $value)) return $value;

        return url(Storage::url(ltrim($value, '/')));
    }

    private function trackingImages(WorkshopSetting $settings): array
    {
        $values = [];
        if ($settings->tracking_banner_enabled && $settings->tracking_banner) $values[] = $settings->tracking_banner;
        if (is_array($settings->tracking_gallery ?? null)) $values = array_merge($values, $settings->tracking_gallery);

        return collect($values)->filter()->map(fn ($value) => $this->publicMediaUrl((string) $value))->filter()->values()->all();
    }

    private function trackingBaseUrl(?Request $request = null): string
    {
        $configured = WorkshopSetting::query()->value('public_track_base_url')
            ?: config('workshop.public_track_url')
            ?: ($request?->header('Origin'))
            ?: config('workshop.frontend_url');

        return rtrim($configured, '/');
    }

    private function scope(Request $r)
    {
        $q = Ticket::query();
        if ($r->user()->role === Role::TECHNICIAN_DESK) {
            $q->where('desk_id', $r->user()->desk_id)->where('technician_id', $r->user()->id);
        }

        return $q;
    }

    private function get(Request $r, int $id): Ticket
    {
        return $this->scope($r)->lockForUpdate()->findOrFail($id);
    }

    private function find(Request $r, int $id): Ticket
    {
        return $this->scope($r)->findOrFail($id);
    }

    private function event(Request $r, Ticket $t, string $action)
    {
        TicketEvent::create(['ticket_id' => $t->id, 'user_id' => $r->user()->id, 'action' => $action, 'metadata' => json_encode(['status' => $t->status])]);
    }

    public function index(Request $r)
    {
        $v = $r->validate([
            'status' => 'sometimes|in:pending_diagnosis,awaiting_customer_approval,assigned_to_desk,awaiting_parts,in_repair,ready_for_delivery,delivered,cancelled',
            'desk_id' => 'sometimes|integer|exists:desks,id',
            'repair_type' => 'sometimes|in:instant,standard',
            'search' => 'sometimes|string|max:100',
        ]);

        $query = $this->scope($r)
            ->where('status', '!=', 'delivered')
            ->when(isset($v['status']), fn ($q) => $q->where('status', $v['status']))
            ->when(isset($v['desk_id']), fn ($q) => $q->where('desk_id', $v['desk_id']))
            ->when(isset($v['repair_type']), fn ($q) => $q->where('repair_type', $v['repair_type']))
            ->when(isset($v['search']), fn ($q) => $q->where(fn ($q) => $q
                ->where('customer_name', 'like', '%'.$v['search'].'%')
                ->orWhere('customer_phone', 'like', '%'.$v['search'].'%')
                ->orWhere('reference', 'like', '%'.$v['search'].'%')
                ->orWhere('brand', 'like', '%'.$v['search'].'%')
                ->orWhere('model', 'like', '%'.$v['search'].'%')
                ->orWhere('serial_imei', 'like', '%'.$v['search'].'%')
                ->orWhere('security_code', 'like', '%'.$v['search'].'%')));

        $columns = ['id', 'reference', 'customer_name', 'customer_phone', 'brand', 'model', 'reported_issue', 'repair_type', 'status', 'estimated_cost', 'parts_cost', 'delivery_due_at', 'timer_remaining_seconds', 'desk_id', 'technician_id', 'created_at'];
        if ($r->user()->role !== Role::TECHNICIAN_DESK) {
            $columns[] = 'security_code';
            $columns[] = 'qr_token';
        }

        $result = $query
            ->select($columns)
            ->with(['desk:id,name', 'technician:id,name,desk_id'])
            ->latest()
            ->paginate(100);
        if ($r->user()->role !== Role::TECHNICIAN_DESK) {
            $result->getCollection()->each(function (Ticket $ticket) use ($r) {
                $ticket->setAttribute('tracking_path', '/track/'.$ticket->qr_token);
                $ticket->setAttribute('tracking_url', $this->trackingBaseUrl($r).'/track/'.$ticket->qr_token);
            });
        }

        return $result;
    }

    public function deliveredArchive(Request $r)
    {
        $v = $r->validate(['search' => 'sometimes|nullable|string|max:100']);
        $query = Ticket::query()->where('status', 'delivered')
            ->when(isset($v['search']), fn ($q) => $q->where(fn ($q) => $q
                ->where('reference', 'like', '%'.$v['search'].'%')
                ->orWhere('customer_name', 'like', '%'.$v['search'].'%')
                ->orWhere('customer_phone', 'like', '%'.$v['search'].'%')
                ->orWhere('brand', 'like', '%'.$v['search'].'%')
                ->orWhere('model', 'like', '%'.$v['search'].'%')
                ->orWhere('serial_imei', 'like', '%'.$v['search'].'%')
                ->orWhere('security_code', 'like', '%'.$v['search'].'%')))
            ->select(['id', 'reference', 'customer_name', 'customer_phone', 'brand', 'model', 'serial_imei', 'security_code', 'repair_type', 'status', 'estimated_cost', 'parts_cost', 'desk_id', 'technician_id', 'delivered_at', 'qr_token'])
            ->with(['desk:id,name', 'technician:id,name,desk_id'])
            ->latest('delivered_at')
            ->paginate(25);

        $query->getCollection()->each(function (Ticket $ticket) use ($r) {
            $ticket->setAttribute('tracking_path', '/track/'.$ticket->qr_token);
            $ticket->setAttribute('tracking_url', $this->trackingBaseUrl($r).'/track/'.$ticket->qr_token);
        });

        return $query;
    }

    public function show(Request $r, int $id)
    {
        $t = $this->find($r, $id);
        $data = $t->load(['desk:id,name', 'technician:id,name,desk_id'])->toArray();
        if ($r->user()->role !== Role::TECHNICIAN_DESK) {
            $data['tracking_path'] = '/track/'.$t->qr_token;
            $data['tracking_url'] = $this->trackingBaseUrl($r).'/track/'.$t->qr_token;
        }
        if ($r->user()->role !== Role::TECHNICIAN_DESK || $t->unlocked_at) {
            $data['device_passcode'] = $t->device_passcode;
        }
        // Surface which required parts are still out of stock for the UI indicator.
        $parts = $t->requested_parts ?? [];
        $data['missing_parts'] = $this->hasMissingParts($parts) ? $this->missingPartNames($parts) : [];

        return $data;
    }

    public function store(Request $r)
    {
        $v = $r->validate(['customer_name' => 'required|string|max:255', 'customer_phone' => 'required|regex:/^\+?[0-9 ()-]{7,30}$/', 'brand' => 'required|string|max:80', 'model' => 'required|string|max:120', 'serial_imei' => 'nullable|string|max:100', 'reported_issue' => 'required|string|max:5000', 'device_passcode' => 'nullable|string|max:255', 'repair_type' => 'nullable|in:instant,standard']);
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $code = collect(range(1, 4))->map(fn () => $alphabet[random_int(0, strlen($alphabet) - 1)])->implode('');
        $token = bin2hex(random_bytes(32));
        $t = null;
        for ($attempt = 0; $attempt < 3 && ! $t; $attempt++) {
            $token = bin2hex(random_bytes(32));
            try {
                $t = DB::transaction(function () use ($r, $v, $code, $token) {
                    $ticket = Ticket::create($v + ['reference' => (string) Str::uuid(), 'security_code_hash' => Hash::make($code), 'security_code' => $code, 'qr_token' => $token, 'created_by' => $r->user()->id]);
                    $this->event($r, $ticket, 'created');

                    return $ticket;
                }, 3);
            } catch (QueryException $e) {
                if (! str_contains(strtolower($e->getMessage()), 'qr_token')) {
                    throw $e;
                }
            }
        }
        abort_unless($t, 500, 'Could not generate a unique tracking token.');
        $trackingUrl = $this->trackingBaseUrl($r).'/track/'.$t->qr_token;
        $a = ['reference' => $t->reference, 'customer_name' => $t->customer_name, 'brand' => $t->brand, 'model' => $t->model, 'reported_issue' => $t->reported_issue, 'tracking_url' => $trackingUrl, 'security_code' => $code];

        return response()->json(['ticket' => $t, 'part_a' => $a, 'part_b' => $a, 'qr_token' => $token], 201);
    }

    public function receipt(Request $r, int $id)
    {
        $t = $this->scope($r)->findOrFail($id);
        $settings = \App\Models\WorkshopSetting::firstOrCreate(['id' => 1], ['name' => 'Nwaat']);
        $a = [
            'reference' => $t->reference,
            'customer_name' => $t->customer_name,
            'brand' => $t->brand,
            'model' => $t->model,
            'reported_issue' => $t->reported_issue,
            'tracking_url' => $this->trackingBaseUrl($r).'/track/'.$t->qr_token,
            'security_code' => $t->security_code,
        ];

        return ['ticket' => $t, 'part_a' => $a, 'part_b' => $a, 'logo' => $settings->logo, 'qr_logo_enabled' => (bool) $settings->qr_logo_enabled, 'qr_logo_thermal' => (bool) $settings->qr_logo_thermal, 'workshop_name' => $settings->name];
    }

    public function queue(Request $r)
    {
        $q = $this->scope($r)->where('status', 'pending_diagnosis');
        $count = (clone $q)->count();

        return ['count' => $count, 'alert' => ['active' => $count > 10, 'threshold' => 10, 'message' => $count > 10 ? 'Diagnosis queue overloaded' : null], 'tickets' => $q->select(['id', 'reference', 'customer_name', 'customer_phone', 'brand', 'model', 'reported_issue', 'repair_type', 'status', 'estimated_cost', 'parts_cost', 'delivery_due_at', 'timer_remaining_seconds', 'desk_id', 'technician_id', 'created_at'])->with(['desk:id,name', 'technician:id,name,desk_id'])->oldest()->paginate(100)];
    }

    public function ready(Request $r)
    {
        return $this->scope($r)->where('status', 'ready_for_delivery')->select(['id', 'reference', 'customer_name', 'customer_phone', 'brand', 'model', 'reported_issue', 'repair_type', 'status', 'estimated_cost', 'parts_cost', 'delivery_due_at', 'timer_remaining_seconds', 'desk_id', 'technician_id', 'created_at'])->with(['desk:id,name', 'technician:id,name,desk_id'])->paginate(100);
    }

    public function routeDesk(Request $r, int $id)
    {
        $v = $r->validate(['desk_id' => 'required|integer|exists:desks,id', 'technician_id' => 'required|integer|exists:users,id']);

        return DB::transaction(function () use ($r, $id, $v) {
            $t = $this->get($r, $id);
            abort_unless(in_array($t->status, ['awaiting_customer_approval', 'awaiting_parts']) && $t->approved_at, 409, 'Customer approval required.');
            $desk = Desk::lockForUpdate()->findOrFail($v['desk_id']);
            $u = User::lockForUpdate()->findOrFail($v['technician_id']);
            abort_unless($desk->active && $u->active && $u->role === Role::TECHNICIAN_DESK && $u->desk_id === $desk->id, 422, 'Invalid desk technician.');
            // If required parts are still out of stock, keep the ticket locked in
            // "awaiting_parts" even after routing; otherwise assign to desk.
            $parts = $t->requested_parts ?? [];
            $nextStatus = (! empty($parts) && $this->hasMissingParts($parts))
                ? 'awaiting_parts'
                : 'assigned_to_desk';
            $t->update($v + ['status' => $nextStatus, 'unlocked_at' => null]);
            $this->event($r, $t, 'routed');

            return $t;
        }, 3);
    }

    public function verify(Request $r, int $id)
    {
        $v = $r->validate(['code' => 'required|alpha_num|size:4']);

        return DB::transaction(function () use ($r, $id, $v) {
            $t = $this->get($r, $id);
            abort_unless(in_array($t->status, ['assigned_to_desk', 'awaiting_parts', 'in_repair']), 409, 'Ticket must be assigned.');
            abort_unless(Hash::check($v['code'], $t->security_code_hash), 422, 'Incorrect security code.');
            // Verifying the desk code unlocks the ticket but does not start the
            // repair clock. The technician explicitly starts the repair next.
            $t->update(['unlocked_at' => now()]);
            $this->event($r, $t, 'code_verified');

            return ['ticket' => $t, 'device_passcode' => $t->device_passcode];
        }, 3);
    }

    public function startRepair(Request $r, int $id)
    {
        $v = $r->validate(['delivery_minutes' => 'sometimes|integer|min:1|max:43200', 'confirm_parts' => 'sometimes|boolean']);

        return DB::transaction(function () use ($r, $id, $v) {
            $t = $this->get($r, $id);
            abort_unless(in_array($t->status, ['assigned_to_desk', 'awaiting_parts']) && $t->unlocked_at, 409, 'Verify the desk code first.');
            // Hard lock: cannot start/resume repair while required parts are out of stock.
            $parts = $t->requested_parts ?? [];
            if (! empty($parts) && $this->hasMissingParts($parts)) {
                abort(409, 'Required parts are still out of stock: '.implode(', ', $this->missingPartNames($parts)));
            }
            $seconds = $t->timer_remaining_seconds !== null
                ? (int) $t->timer_remaining_seconds
                : ((int) ($v['delivery_minutes'] ?? 0) > 0
                    ? (int) $v['delivery_minutes'] * 60
                    : (int) (config('workshop.repair_durations.'.($t->repair_type ?: 'standard'), 1440) * 60));
            abort_unless($seconds > 0, 422, 'Repair time is required to start the repair.');
            // Technician explicitly confirms parts usage -> deduct stock now.
            if (! empty($parts) && (bool) ($v['confirm_parts'] ?? false)) {
                $this->deductConfirmedParts($r, $t);
            }
            $t->update([
                'status' => 'in_repair',
                'repair_started_at' => $t->repair_started_at ?? now(),
                'delivery_due_at' => now()->addSeconds($seconds),
                'timer_remaining_seconds' => null,
            ]);
            $this->event($r, $t, 'repair_started');

            return $t->fresh();
        }, 3);
    }

    public function confirmParts(Request $r, int $id)
    {
        abort(410, 'Parts are deducted only when Start Repair is confirmed.');
    }

    public function status(Request $r, int $id)
    {
        $v = $r->validate(['status' => 'sometimes|in:pending_diagnosis,awaiting_customer_approval,assigned_to_desk,awaiting_parts,in_repair,ready_for_delivery,cancelled', 'diagnosis' => 'sometimes|nullable|string|max:5000', 'notes' => 'sometimes|nullable|string|max:5000', 'estimated_cost' => 'sometimes|numeric|min:0|max:999999999', 'approved' => 'sometimes|boolean', 'delivery_minutes' => 'sometimes|integer|min:1|max:43200', 'repair_type' => 'sometimes|in:instant,standard', 'currency' => 'sometimes|in:SYP,USD', 'exchange_rate' => 'sometimes|numeric|min:0.0001|max:999999999', 'services' => 'sometimes|array|max:50', 'services.*.name' => 'required|string|max:255', 'services.*.price' => 'required|numeric|min:0|max:999999', 'requested_parts' => 'sometimes|nullable|array|max:50', 'requested_parts.*.inventory_item_id' => 'required|integer|distinct|exists:inventory_items,id', 'requested_parts.*.quantity' => 'required|integer|min:1|max:10000']);

        return DB::transaction(function () use ($r, $id, $v) {
            $t = $this->get($r, $id);
            abort_if(in_array($t->status, ['delivered', 'cancelled']), 409, 'Ticket is closed.');
            $role = $r->user()->role;
            if (array_key_exists('currency', $v) || array_key_exists('exchange_rate', $v)) {
                abort_unless(in_array($role, [Role::ADMIN, Role::DIAGNOSIS_DESK], true), 403, 'Currency is selected during diagnosis only.');
                abort_unless(in_array($t->status, ['pending_diagnosis', 'awaiting_customer_approval']), 409, 'Currency is already locked for this ticket.');
                $v['currency'] = $v['currency'] ?? $t->currency ?? 'SYP';
                if ($v['currency'] === 'USD') {
                    $v['exchange_rate'] = 1;
                } else {
                    $v['exchange_rate'] = $v['exchange_rate'] ?? $t->exchange_rate;
                    if (! isset($v['exchange_rate']) || (float) $v['exchange_rate'] <= 0) {
                        abort(422, 'Exchange rate is required for SYP tickets.');
                    }
                }
            }
            $next = $v['status'] ?? $t->status;
            $legacyStart = $t->status === 'assigned_to_desk'
                && $t->unlocked_at
                && array_key_exists('delivery_minutes', $v);
            if ($legacyStart) {
                $next = 'in_repair';
                $v['status'] = 'in_repair';
            }
            if ($role === Role::TECHNICIAN_DESK) {
                abort_unless($t->unlocked_at && (in_array($t->status, ['awaiting_parts', 'in_repair', 'ready_for_delivery']) || $legacyStart), 403, 'Verify desk code first.');
                abort_if(array_intersect(array_keys($v), ['diagnosis', 'estimated_cost', 'approved', 'services', 'requested_parts']), 403);
                abort_unless(in_array($next, ['awaiting_parts', 'in_repair', 'ready_for_delivery']), 403);
                abort_unless(! ($t->status === 'awaiting_parts' && $next === 'in_repair'), 403, 'Use Start Repair to resume the timer.');
            }
            if ($role === Role::DIAGNOSIS_DESK) {
                abort_unless(in_array($t->status, ['pending_diagnosis', 'awaiting_customer_approval']) && in_array($next, ['pending_diagnosis', 'awaiting_customer_approval']) && ! array_key_exists('approved', $v), 403);
            }
            if ($role === Role::RECEPTION) {
                abort_unless(in_array($t->status, ['awaiting_customer_approval', 'awaiting_parts']) && $next === $t->status && count(array_diff(array_keys($v), ['approved', 'repair_type'])) === 0, 403);
            }
            $transitions = ['pending_diagnosis' => ['awaiting_customer_approval', 'awaiting_parts', 'cancelled'], 'awaiting_customer_approval' => ['awaiting_parts', 'cancelled'], 'assigned_to_desk' => ['awaiting_parts', 'in_repair', 'cancelled'], 'awaiting_parts' => ['in_repair', 'cancelled'], 'in_repair' => ['awaiting_parts', 'ready_for_delivery', 'cancelled'], 'ready_for_delivery' => ['cancelled']];
            abort_unless($next === $t->status || in_array($next, $transitions[$t->status] ?? []), 409, 'Invalid status transition.');
            abort_unless(! ($t->status === 'awaiting_parts' && $next === 'in_repair'), 403, 'Use Start Repair to resume the timer.');
            // Hard lock: while in "awaiting_parts", cannot move away until all
            // required parts are back in stock (except cancellation).
            if ($t->status === 'awaiting_parts' && $next !== 'awaiting_parts' && $next !== 'cancelled') {
                $parts = $t->requested_parts ?? [];
                if (! empty($parts) && $this->hasMissingParts($parts)) {
                    abort(409, 'Required parts are still out of stock: '.implode(', ', $this->missingPartNames($parts)));
                }
            }
            $approve = false;
            if (array_key_exists('approved', $v)) {
                abort_unless(in_array($role, [Role::ADMIN, Role::RECEPTION]) && in_array($t->status, ['awaiting_customer_approval', 'awaiting_parts']), 403);
                $approve = (bool) $v['approved'];
                $t->approved_at = $approve ? now() : null;
                unset($v['approved']);
            }
            if (array_key_exists('requested_parts', $v)) {
                // Priced from inventory but not deducted yet: diagnosis only
                // builds the estimate and the total repair price.
                $v['requested_parts'] = $this->priceRequestedParts($v['requested_parts'] ?? [], (string) ($v['currency'] ?? $t->currency ?? 'SYP'));
                $t->parts_cost = $this->partsTotal($v['requested_parts']);
                // Stock availability guard: if any requested part is out of stock
                // (or insufficient), lock the ticket in "awaiting_parts" so the
                // repair cannot start until the part is restocked.
                if ($role !== Role::DIAGNOSIS_DESK && ! empty($v['requested_parts']) && $this->hasMissingParts($v['requested_parts'])) {
                    $next = 'awaiting_parts';
                    $v['status'] = 'awaiting_parts';
                }
            }
            if (isset($v['delivery_minutes'])) {
                abort_unless(in_array($t->status, ['assigned_to_desk', 'in_repair']) && $t->unlocked_at, 409);
                $t->delivery_due_at = now()->addMinutes($v['delivery_minutes']);
                $t->repair_started_at ??= now();
                $t->timer_remaining_seconds = null;
                unset($v['delivery_minutes']);
            }
            if ($next === 'awaiting_parts' && $t->status === 'in_repair') {
                $t->timer_remaining_seconds = $t->delivery_due_at
                    ? max(0, (int) now()->diffInSeconds($t->delivery_due_at, false))
                    : null;
                $t->delivery_due_at = null;
            }
            if ($next === 'in_repair' && $t->status === 'awaiting_parts') {
                abort_unless($t->timer_remaining_seconds, 409, 'No paused repair time is available.');
            }
            if ($t->status === 'awaiting_customer_approval' && array_intersect(array_keys($v), ['estimated_cost', 'services', 'requested_parts', 'diagnosis'])) {
                $t->approved_at = null;
            }
            $t->fill($v)->save();
            // Stock is NOT deducted on approval. Deduction happens only when
            // the technician explicitly confirms the parts were used.
            $this->event($r, $t, 'updated');

            return $t;
        }, 3);
    }

    private function priceRequestedParts(?array $parts, string $currency = 'SYP'): array
    {
        if (! $parts) {
            return [];
        }
        $items = InventoryItem::whereIn('id', array_column($parts, 'inventory_item_id'))->get()->keyBy('id');

        return collect($parts)->map(function (array $part) use ($items, $currency) {
            $item = $items->get((int) $part['inventory_item_id']);
            abort_unless($item, 422, 'Invalid inventory item.');

            return [
                'inventory_item_id' => $item->id,
                'name' => $item->name,
                'quantity' => (int) $part['quantity'],
                'currency' => $currency,
                'unit_price' => (float) ($currency === 'USD' ? $item->price_usd : $item->price_syp),
            ];
        })->values()->all();
    }

    private function partsTotal(array $parts): float
    {
        $cents = 0;
        foreach ($parts as $part) {
            $cents += (int) round((float) $part['unit_price'] * 100) * (int) $part['quantity'];
        }

        return $cents / 100;
    }

    /**
     * Deducts the approved spare parts from stock. Only quantities that were
     * not already deducted (after a previous approval) are taken.
     */
    private function deductApprovedParts(Request $r, Ticket $t): void
    {
        $deducted = $t->deducted_parts ?? [];
        foreach ($t->requested_parts as $part) {
            $id = (int) $part['inventory_item_id'];
            $quantity = (int) $part['quantity'];
            $remaining = $quantity - (int) ($deducted[$id] ?? 0);
            if ($remaining <= 0) {
                continue;
            }
            $item = InventoryItem::lockForUpdate()->findOrFail($id);
            abort_unless($item->active && $item->stock_quantity >= $remaining, 409, 'Insufficient stock for '.$item->name.'.');
            $item->decrement('stock_quantity', $remaining);
            InventoryTransaction::create(['ticket_id' => $t->id, 'inventory_item_id' => $item->id, 'user_id' => $r->user()->id, 'quantity' => $remaining, 'unit_cost' => $item->unit_cost]);
            $deducted[$id] = $quantity;
        }
        $t->deducted_parts = $deducted;
        $t->save();
        $this->event($r, $t, 'parts_deducted');
    }

    /**
     * Deducts the confirmed spare parts from stock. Used when the technician
     * explicitly confirms the parts were used for the repair.
     */
    private function deductConfirmedParts(Request $r, Ticket $t, ?array $parts = null): void
    {
        $parts = $parts ?? ($t->requested_parts ?? []);
        if (empty($parts)) {
            return;
        }
        $priced = $this->priceRequestedParts($parts, (string) ($t->currency ?? 'SYP'));
        $deducted = $t->deducted_parts ?? [];
        foreach ($priced as $part) {
            $id = (int) $part['inventory_item_id'];
            $quantity = (int) $part['quantity'];
            $remaining = $quantity - (int) ($deducted[$id] ?? 0);
            if ($remaining <= 0) {
                continue;
            }
            $item = InventoryItem::lockForUpdate()->findOrFail($id);
            abort_unless($item->active && $item->stock_quantity >= $remaining, 409, 'Insufficient stock for '.$item->name.'.');
            $item->decrement('stock_quantity', $remaining);
            InventoryTransaction::create(['ticket_id' => $t->id, 'inventory_item_id' => $item->id, 'user_id' => $r->user()->id, 'quantity' => $remaining, 'unit_cost' => $item->unit_cost]);
            $deducted[$id] = $quantity;
        }
        $t->deducted_parts = $deducted;
        $t->save();
        $this->event($r, $t, 'parts_confirmed');
    }

    private function hasMissingParts(array $parts): bool
    {
        foreach ($parts as $part) {
            $id = (int) ($part['inventory_item_id'] ?? 0);
            $qty = (int) ($part['quantity'] ?? 0);
            $item = InventoryItem::find($id);
            if (! $item || ! $item->active || (int) $item->stock_quantity < $qty) {
                return true;
            }
        }

        return false;
    }

    private function missingPartNames(array $parts): array
    {
        $names = [];
        foreach ($parts as $part) {
            $id = (int) ($part['inventory_item_id'] ?? 0);
            $qty = (int) ($part['quantity'] ?? 0);
            $item = InventoryItem::find($id);
            if (! $item || ! $item->active || (int) $item->stock_quantity < $qty) {
                $names[] = $item ? $item->name : ('#'.$id);
            }
        }

        return $names;
    }

    public function consume(Request $r, int $id)
    {
        $v = $r->validate(['parts' => 'required|array|min:1|max:50', 'parts.*.inventory_item_id' => 'required|integer|distinct|exists:inventory_items,id', 'parts.*.quantity' => 'required|integer|min:1|max:10000']);

        return DB::transaction(function () use ($r, $id, $v) {
            $t = $this->get($r, $id);
            abort(410, 'Parts are deducted only when Start Repair is confirmed.');
            $lines = collect($v['parts'])->sortBy('inventory_item_id');
            $total = 0;
            foreach ($lines as $line) {
                $p = InventoryItem::lockForUpdate()->findOrFail($line['inventory_item_id']);
                abort_unless($p->active && $p->stock_quantity >= $line['quantity'], 409, 'Insufficient stock.');
                $p->decrement('stock_quantity', $line['quantity']);
                InventoryTransaction::create(['ticket_id' => $t->id, 'inventory_item_id' => $p->id, 'user_id' => $r->user()->id, 'quantity' => $line['quantity'], 'unit_cost' => $p->unit_cost]);
                $total += (int) round((float) $p->unit_cost * 100) * $line['quantity'];
            }
            $t->parts_cost = ((int) round((float) $t->parts_cost * 100) + $total) / 100;
            if ($t->status === 'awaiting_customer_approval') {
                $t->approved_at = null;
            }
            $t->save();
            $this->event($r, $t, 'parts_consumed');

            return $t;
        }, 3);
    }

    public function checkout(Request $r, int $id)
    {
        $v = $r->validate(['settlement_mode' => 'sometimes|in:cash,credit']);
        $v = array_merge(['settlement_mode' => 'cash'], $v);

        return DB::transaction(function () use ($r, $id, $v) {
            $t = $this->get($r, $id);
            abort_unless($t->status === 'ready_for_delivery', 409, 'Ticket is not ready.');
            $currency = $t->currency ?: 'SYP';
            $exchangeRate = (float) ($t->exchange_rate ?: 1);
            $cashbox = $currency;
            abort_if($v['settlement_mode'] === 'cash' && ! Cashbox::where('currency', $cashbox)->where('active', true)->exists(), 422, 'Selected cashbox is not active.');
            $t->update(['status' => 'delivered', 'delivered_at' => now()]);
            $total = (float) $t->estimated_cost + (float) $t->parts_cost;
            $person = Person::where('phone', $t->customer_phone)->first();
            $invoice = AccountingInvoice::firstOrCreate(
                ['ticket_id' => $t->id],
                [
                    'type' => 'repair',
                    'invoice_number' => 'R-'.$t->id,
                    'counterparty_name' => $t->customer_name,
                    'currency' => $currency,
                    'exchange_rate' => $exchangeRate,
                    'person_id' => $person?->id,
                    'total' => $total,
                    'total_usd' => $currency === 'USD' ? $total : $total / $exchangeRate,
                    'payment_status' => $v['settlement_mode'] === 'cash' ? 'paid' : 'unpaid',
                    'paid_amount' => $v['settlement_mode'] === 'cash' ? $total : 0,
                    'created_by' => $r->user()->id,
                ],
            );
            if ($v['settlement_mode'] === 'cash') {
                CashTransaction::firstOrCreate(['reference' => 'TICKET-DELIVERY-'.$t->id], ['box' => $cashbox, 'direction' => 'IN', 'category' => 'repair', 'amount' => $total, 'exchange_rate' => $exchangeRate, 'description' => 'Repair payment #'.$t->id, 'invoice_id' => $invoice->id, 'ticket_id' => $t->id, 'person_id' => $person?->id, 'user_id' => $r->user()->id]);
            }
            $t->update(['counterparty_id' => $person?->id, 'settlement_mode' => $v['settlement_mode'], 'payment_status' => $v['settlement_mode'] === 'cash' ? 'paid' : 'unpaid']);
            $this->event($r, $t, 'delivered');

            return $t;
        }, 3);
    }

    public function track(string $token)
    {
        abort_unless(preg_match('/^[a-f0-9]{64}$/', $token), 404);
        $t = Ticket::where('qr_token', $token)->firstOrFail();
        $settings = WorkshopSetting::firstOrCreate(['id' => 1], ['name' => 'Nwaat']);

        return [
            'reference' => $t->reference, 'customer_name' => $t->customer_name, 'customer_phone' => $t->customer_phone,
            'brand' => $t->brand, 'model' => $t->model, 'status' => $t->status,
            'repair_type' => $t->repair_type, 'cost' => number_format((float) $t->estimated_cost + (float) $t->parts_cost, 2, '.', ''),
            'delivery_due_at' => $t->delivery_due_at,
            'remaining_seconds' => $t->status === 'awaiting_parts' ? $t->timer_remaining_seconds : (in_array($t->status, ['delivered', 'cancelled', 'ready_for_delivery']) ? 0 : ($t->delivery_due_at ? max(0, (int) now()->diffInSeconds($t->delivery_due_at, false)) : null)),
            'updated_at' => $t->updated_at,
            'center' => [
                'name' => $settings->name, 'logo' => $this->publicMediaUrl($settings->logo),
                'phone' => $settings->phone, 'whatsapp' => $settings->phone, 'address' => $settings->address,
                'welcome_text' => $settings->tracking_welcome_text, 'footer_text' => $settings->tracking_footer_text,
                'warranty_notes' => $settings->tracking_warranty_notes, 'images' => $this->trackingImages($settings),
            ],
        ];
    }
}
