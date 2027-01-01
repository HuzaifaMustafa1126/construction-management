<?php

namespace App\Enums;

enum WorkerTrade: string
{
    case Mason = 'mason';
    case Helper = 'helper';
    case Electrician = 'electrician';
    case Plumber = 'plumber';
    case Carpenter = 'carpenter';
    case Painter = 'painter';
    case SteelFixer = 'steel_fixer';
    case Operator = 'operator';
    case Welder = 'welder';
    case Supervisor = 'supervisor';
    case Other = 'other';

    public function label(): string
    {
        return ucwords(str_replace('_', ' ', $this->value));
    }
}
