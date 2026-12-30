<?php

use App\Enums\Role;

$technicians = [];

foreach (range(1, 5) as $deskNumber) {
    $prefix = $deskNumber === 1 ? 'TECHNICIAN' : "TECHNICIAN_{$deskNumber}";

    $technicians[] = [
        'name' => env("{$prefix}_NAME", "Technician {$deskNumber}"),
        'email' => env("{$prefix}_EMAIL"),
        'password' => env("{$prefix}_PASSWORD"),
        'role' => Role::TECHNICIAN_DESK->value,
        'desk_name' => env("{$prefix}_DESK_NAME", "Desk {$deskNumber}"),
    ];
}

return [
    // Empty emails disable entries; keep account passwords in environment variables.
    'accounts' => [
        [
            'name' => env('ADMIN_NAME', 'Workshop Administrator'),
            'email' => env('ADMIN_EMAIL'),
            'password' => env('ADMIN_PASSWORD'),
            'role' => Role::ADMIN->value,
        ],
        [
            'name' => env('RECEPTION_NAME', 'Reception'),
            'email' => env('RECEPTION_EMAIL'),
            'password' => env('RECEPTION_PASSWORD'),
            'role' => Role::RECEPTION->value,
        ],
        [
            'name' => env('DIAGNOSIS_NAME', 'Diagnosis Desk'),
            'email' => env('DIAGNOSIS_EMAIL'),
            'password' => env('DIAGNOSIS_PASSWORD'),
            'role' => Role::DIAGNOSIS_DESK->value,
        ],
        ...$technicians,
    ],
];
