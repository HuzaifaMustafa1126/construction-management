<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class DailySiteReportMaterialResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'material_id' => $this->material_id,
            'material_name_snapshot' => $this->material_name_snapshot,
            'quantity' => $this->quantity,
            'unit_snapshot' => $this->unit_snapshot,
            'notes' => $this->notes,
        ];
    }
}
