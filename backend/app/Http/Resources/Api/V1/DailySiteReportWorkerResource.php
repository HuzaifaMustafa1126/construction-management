<?php

namespace App\Http\Resources\Api\V1;

use App\Models\DailySiteReportWorker;
use Brick\Math\BigDecimal;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class DailySiteReportWorkerResource extends JsonResource
{
    public function __construct(DailySiteReportWorker $resource, private readonly bool $showHours = false)
    {
        parent::__construct($resource);
    }

    public function manHours(): ?BigDecimal
    {
        return $this->hours === null ? null : BigDecimal::of($this->hours)->multipliedBy($this->workers_present);
    }

    public function toArray(Request $request): array
    {
        return [
            'worker_type' => $this->worker_type,
            'workers_present' => $this->workers_present,
            'hours' => $this->when($this->showHours, fn () => $this->hours),
            'man_hours' => $this->when($this->showHours, fn () => $this->manHours()?->__toString()),
        ];
    }
}
