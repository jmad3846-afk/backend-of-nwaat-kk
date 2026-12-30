<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Person extends Model
{
    public const TYPES = ['customer', 'supplier', 'both'];

    protected $guarded = ['id'];

    public function invoices()
    {
        return $this->hasMany(AccountingInvoice::class);
    }
}
