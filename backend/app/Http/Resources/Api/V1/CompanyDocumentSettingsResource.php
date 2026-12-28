<?php

namespace App\Http\Resources\Api\V1;

use App\Services\DocumentTemplateRegistry;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CompanyDocumentSettingsResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $definition = app(DocumentTemplateRegistry::class)->definition($this->resource['document_type']);

        return $this->resource + [
            'defaults' => $definition['defaults'],
            'options' => $definition['options'],
            'optional_sections' => $definition['section_order'],
            'mandatory_sections' => $definition['mandatory_sections'],
        ];
    }
}
