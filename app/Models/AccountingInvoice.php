<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AccountingInvoice extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['total' => 'decimal:2', 'total_usd' => 'decimal:2', 'exchange_rate' => 'decimal:4', 'paid_amount' => 'decimal:2'];
    }

    public function lines()
    {
        return $this->hasMany(AccountingInvoiceLine::class, 'invoice_id');
    }

    public function person()
    {
        return $this->belongsTo(Person::class);
    }
}
