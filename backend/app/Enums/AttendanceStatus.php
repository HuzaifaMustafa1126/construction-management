<?php

namespace App\Enums;

enum AttendanceStatus: string
{
    case Present = 'present';
    case Absent = 'absent';
    case HalfDay = 'half_day';
    case Leave = 'leave';

    public function label(): string
    {
        return ucwords(str_replace('_', ' ', $this->value));
    }
}
