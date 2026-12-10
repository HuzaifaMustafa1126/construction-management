<?php

namespace App\Services;

use App\Models\DailySiteReport;
use App\Models\Material;
use App\Models\MaterialCategory;
use App\Models\MeasurementUnit;
use App\Models\User;
use Illuminate\Validation\ValidationException;

class DailySiteReportMaterialService
{
    public static function canAccess(?User $actor): bool
    {
        return $actor !== null && ! $actor->hasRole('client') && $actor->can('materials.view');
    }

    public function replace(DailySiteReport $report, array $rows): array
    {
        $existing = $report->materials()->reorder('material_id')->lockForUpdate()->get()->keyBy('material_id');
        $desired = collect($rows)->keyBy('material_id');
        $new = $desired->diffKeys($existing);
        $removed = $existing->diffKeys($desired);
        $snapshots = $this->snapshots($report->company_id, $rows, $new->keys()->all());
        $updated = 0;

        foreach ($desired as $id => $row) {
            $values = [
                'quantity' => is_float($row['quantity']) ? number_format($row['quantity'], 3, '.', '') : $row['quantity'],
                'notes' => $row['notes'] ?? null,
            ];
            if ($entry = $existing->get($id)) {
                $entry->fill($values);
                if ($entry->isDirty()) {
                    $entry->save();
                    $updated++;
                }
            } else {
                $entry = $report->materials()->make($values);
                $entry->company_id = $report->company_id;
                $entry->material_id = $id;
                $entry->material_name_snapshot = $snapshots[$id]['name'];
                $entry->unit_snapshot = $snapshots[$id]['unit'];
                $entry->save();
            }
        }

        foreach ($removed as $entry) {
            $entry->delete();
        }

        return [
            'changed' => $new->isNotEmpty() || $updated > 0 || $removed->isNotEmpty(),
            'previous_count' => $existing->count(),
            'new_count' => $desired->count(),
            'created' => $new->count(),
            'updated' => $updated,
            'removed' => $removed->count(),
        ];
    }

    private function snapshots(int $companyId, array $rows, array $newIds): array
    {
        if ($newIds === []) {
            return [];
        }

        // The aggregate already holds the report lock and any activity reference locks.
        // Catalog writes acquire only their own row and FK locks. Read materials before
        // units and categories to match material FK writes. Inventory rows are never locked.
        $materials = Material::query()->forCompany($companyId)
            ->whereKey($newIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $units = MeasurementUnit::query()->availableTo($companyId)
            ->whereKey($materials->pluck('measurement_unit_id')->unique()->all())
            ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $categories = MaterialCategory::withTrashed()->forCompany($companyId)
            ->whereKey($materials->pluck('material_category_id')->filter()->unique()->all())
            ->orderBy('id')->lockForUpdate()->get()->keyBy('id');

        $snapshots = [];
        foreach ($rows as $index => $row) {
            $id = $row['material_id'];
            if (! in_array((int) $id, $newIds, true)) {
                continue;
            }
            $material = $materials->get($id);
            $unit = $units->get($material?->measurement_unit_id);
            if (! $material?->is_active || ! $unit?->is_active
                || ($material->material_category_id !== null && ! $categories->has($material->material_category_id))
                || mb_strlen($material->name) > 255 || mb_strlen($unit->symbol) > 50) {
                throw ValidationException::withMessages(["materials.{$index}.material_id" => 'The selected material is unavailable.']);
            }

            $snapshots[$id] = ['name' => $material->name, 'unit' => $unit->symbol];
        }

        return $snapshots;
    }
}
