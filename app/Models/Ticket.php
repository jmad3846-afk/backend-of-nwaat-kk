<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Ticket extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['security_code_hash', 'security_code', 'qr_token', 'device_passcode'];

    protected function casts(): array
    {
        return ['device_passcode' => 'encrypted', 'security_code' => 'encrypted', 'approved_at' => 'datetime', 'unlocked_at' => 'datetime', 'repair_started_at' => 'datetime', 'delivery_due_at' => 'datetime', 'delivered_at' => 'datetime', 'services' => 'array', 'requested_parts' => 'array', 'deducted_parts' => 'array', 'estimated_cost' => 'decimal:2', 'parts_cost' => 'decimal:2'];
    }

    public function desk()
    {
        return $this->belongsTo(Desk::class);
    }

    public function technician()
    {
        return $this->belongsTo(User::class, 'technician_id');
    }

    public function transactions()
    {
        return $this->hasMany(InventoryTransaction::class);
    }
}
