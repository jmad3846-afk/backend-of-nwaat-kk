<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Voucher extends Model
{
    protected $guarded = ['id'];
    protected $casts = ['amount' => 'decimal:2', 'exchange_rate' => 'decimal:4', 'voided_at' => 'datetime'];
    public function person() { return $this->belongsTo(Person::class); }
    public function invoice() { return $this->belongsTo(AccountingInvoice::class); }
    public function allocations() { return $this->hasMany(VoucherAllocation::class); }
}
