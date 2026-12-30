<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class VoucherAllocation extends Model
{
    protected $guarded = ['id'];
    protected $casts = ['amount' => 'decimal:2', 'fx_gain_loss' => 'decimal:2'];
}
