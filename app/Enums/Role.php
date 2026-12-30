<?php

namespace App\Enums;

enum Role: string
{
    case ADMIN = 'ADMIN';
    case RECEPTION = 'RECEPTION';
    case DIAGNOSIS_DESK = 'DIAGNOSIS_DESK';
    case TECHNICIAN_DESK = 'TECHNICIAN_DESK';
}
