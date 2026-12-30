<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Cashbox extends Model
{
    protected $guarded = ['id'];
    protected function casts(): array { return ['opening_balance' => 'decimal:2', 'active' => 'boolean']; }
}
