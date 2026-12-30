<?php

namespace App\Models;

use App\Enums\Role;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Desk extends Model
{
    protected $attributes = ['active' => true];

    public function technicians(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function activeTechnician(): HasOne
    {
        return $this->hasOne(User::class)
            ->where('role', Role::TECHNICIAN_DESK->value)
            ->where('active', true);
    }

    public function tickets()
    {
        return $this->hasMany(Ticket::class);
    }

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['active' => 'boolean'];
    }
}
