<?php

namespace App\Enums;

enum WorkerStatus: string
{
    case Active = 'active';
    case Inactive = 'inactive';

    public function label(): string
    {
        return ucwords(str_replace('_', ' ', $this->value));
    }
}
