<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class DailySiteReportActivityResource extends JsonResource
{
    public function __construct($resource, private readonly bool $canReadPhase, private readonly bool $canReadTask)
    {
        parent::__construct($resource);
    }

    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'phase_id' => $this->when($this->canReadPhase, $this->phase_id),
            'task_id' => $this->when($this->canReadTask, $this->task_id),
            'phase_name_snapshot' => $this->when($this->canReadPhase, $this->phase_name_snapshot),
            'task_title_snapshot' => $this->when($this->canReadTask, $this->task_title_snapshot),
            'description' => $this->description,
            'quantity' => $this->quantity,
            'unit' => $this->unit,
            'progress_percentage' => $this->progress_percentage,
        ];
    }
}
