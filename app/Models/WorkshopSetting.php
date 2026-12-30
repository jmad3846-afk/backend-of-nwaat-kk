<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WorkshopSetting extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'tracking_banner_enabled' => 'boolean',
        'qr_logo_enabled' => 'boolean',
        'qr_logo_thermal' => 'boolean',
    ];
}
