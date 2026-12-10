<?php

namespace App\Http\Requests\Api\V1\Concerns;

use App\Models\DailySiteReportWorker;
use Closure;
use Illuminate\Validation\Rule;

trait DailySiteReportRules
{
    protected function contentRules(bool $updating = false): array
    {
        $sometimes = $updating ? ['sometimes'] : [];

        return [
            'report_date' => [...$sometimes, 'required', 'date'],
            'title' => [...$sometimes, 'required', 'string', 'max:255'],
            'work_completed' => [...$sometimes, 'required', 'string', 'max:10000'],
            'work_in_progress' => [...$sometimes, 'nullable', 'string', 'max:10000'],
            'issues' => [...$sometimes, 'nullable', 'string', 'max:10000'],
            'delays' => [...$sometimes, 'nullable', 'string', 'max:10000'],
            'delay_reason' => [...$sometimes, 'nullable', 'string', 'max:5000'],
            'weather_conditions' => [...$sometimes, 'nullable', 'string', 'max:255'],
            'temperature' => ['bail', 'nullable', 'numeric', 'decimal:0,1', 'between:-80,65', $this->decimalFloatScale(1)],
            'safety_notes' => ['nullable', 'string', 'max:5000'],
            'visitor_notes' => ['nullable', 'string', 'max:5000'],
            'general_notes' => [...$sometimes, 'nullable', 'string', 'max:10000'],
            'progress_percentage' => [...$sometimes, 'nullable', 'integer', 'between:0,100'],
            'workers' => [$updating ? 'sometimes' : 'present', 'array', 'max:50'],
            'workers.*.worker_type' => ['required', 'string', 'distinct', Rule::in(DailySiteReportWorker::TYPES)],
            'workers.*.workers_present' => ['required', 'integer', 'min:0'],
            'workers.*.hours' => ['bail', 'nullable', 'numeric', 'decimal:0,2', 'between:0,24', $this->decimalFloatScale(2)],
            'activities' => ['sometimes', 'array', 'list', 'max:100'],
            'activities.*' => ['required', 'array:id,phase_id,task_id,description,quantity,unit,progress_percentage'],
            'activities.*.id' => $updating ? ['sometimes', 'required', 'integer', 'min:1', 'distinct'] : ['missing'],
            'activities.*.phase_id' => ['nullable', 'integer', 'min:1'],
            'activities.*.task_id' => ['nullable', 'integer', 'min:1'],
            'activities.*.description' => ['required', 'string', 'max:2000'],
            'activities.*.quantity' => ['bail', 'nullable', 'required_with:activities.*.unit', 'numeric', 'decimal:0,3', 'min:0', 'max:999999999.999', $this->decimalFloatScale(3)],
            'activities.*.unit' => ['nullable', 'required_with:activities.*.quantity', 'string', 'max:50'],
            'activities.*.progress_percentage' => ['bail', 'nullable', 'numeric', 'decimal:0,2', 'between:0,100', $this->decimalFloatScale(2)],
            'materials' => ['sometimes', 'array', 'list', 'max:100'],
            'materials.*' => ['required', 'array:material_id,quantity,notes'],
            'materials.*.material_id' => ['required', 'integer', 'min:1', 'distinct', function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_int($value) && (! is_string($value) || ! preg_match('/\A[1-9][0-9]*\z/', $value))) {
                    $fail('The :attribute field must be a positive integer.');
                }
            }],
            'materials.*.quantity' => ['bail', 'required', 'numeric', 'decimal:0,3', 'min:0.001', 'max:99999999999.999', $this->decimalFloatScale(3)],
            'materials.*.notes' => ['nullable', 'string', 'max:255'],
        ];
    }

    private function decimalFloatScale(int $places): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($places): void {
            // PHP's string cast can hide trailing digits of decoded JSON numbers.
            if (is_float($value) && (! is_finite($value) || round($value, $places) !== $value)) {
                $fail("The :attribute field must have at most {$places} decimal places.");
            }
        };
    }

    protected function protectedRules(): array
    {
        return [
            'company_id' => ['prohibited'], 'project_id' => ['prohibited'],
            'total_workers_present' => ['prohibited'], 'status' => ['prohibited'],
            'man_hours' => ['prohibited'], 'total_man_hours' => ['prohibited'],
            'workers.*.man_hours' => ['prohibited'], 'workers.*.total_man_hours' => ['prohibited'],
            'is_client_visible' => ['prohibited'], 'created_by' => ['prohibited'],
            'submitted_by' => ['prohibited'], 'submitted_at' => ['prohibited'],
            'reviewed_by' => ['prohibited'], 'reviewed_at' => ['prohibited'],
            'review_notes' => ['prohibited'],
        ];
    }
}
