<?php

namespace App\Services;

use App\Models\DailySiteReport;
use App\Models\DailySiteReportActivity;
use App\Models\ProjectPhase;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class DailySiteReportActivityService
{
    public function replace(DailySiteReport $report, User $actor, array $rows): array
    {
        // S4 writes lock the project first. Take that lock before reading children or references.
        $project = $report->project()->lockForUpdate()->first();
        if (! $project || ! $actor->can('view', $project)) {
            $this->unavailable('activities');
        }

        $canReadPhase = $actor->can('viewAny', [ProjectPhase::class, $project]);
        $canReadTask = $actor->can('viewAny', [Task::class, $project]);
        $existing = $report->activities()->lockForUpdate()->get()->keyBy('id');
        $retainedIds = array_column($rows, 'id');
        $removed = $existing->except($retainedIds);
        foreach ($removed as $activity) {
            if ($this->hasRestrictedBinding($activity, $canReadPhase, $canReadTask)) {
                $this->unavailable('activities');
            }
        }

        $selections = [];
        foreach ($rows as $index => $row) {
            $activity = isset($row['id']) ? $existing->get((int) $row['id']) : $report->activities()->make();
            if (! $activity) {
                $this->unavailable("activities.{$index}.id");
            }
            // A redacted reference must be omitted, even if the submitted value happens to match.
            if ($activity->exists && ! $canReadPhase && array_key_exists('phase_id', $row)) {
                $this->unavailable("activities.{$index}.phase_id");
            }
            if ($activity->exists && ! $canReadTask && array_key_exists('task_id', $row)) {
                $this->unavailable("activities.{$index}.task_id");
            }

            $phaseId = $this->reference($row, 'phase_id', $activity->phase_id);
            $taskId = $this->reference($row, 'task_id', $activity->task_id);
            $phaseChanged = $this->changed($row, 'phase_id', $activity->phase_id, $activity->phase_name_snapshot);
            $taskChanged = $this->changed($row, 'task_id', $activity->task_id, $activity->task_title_snapshot);
            if ($phaseChanged || $taskChanged) {
                if ((! $canReadPhase && ($phaseId !== null || $phaseChanged))
                    || (! $canReadTask && ($taskId !== null || $taskChanged))
                    || $this->hasRestrictedBinding($activity, $canReadPhase, $canReadTask)) {
                    $this->unavailable("activities.{$index}.".($taskChanged ? 'task_id' : 'phase_id'));
                }
            }

            $selections[$index] = compact('activity', 'phaseId', 'taskId', 'phaseChanged', 'taskChanged');
        }

        $changed = array_filter($selections, fn (array $selection): bool => $selection['phaseChanged'] || $selection['taskChanged']);
        $taskIds = array_filter(array_column($changed, 'taskId'), fn ($id): bool => $id !== null);
        $tasks = $taskIds === [] ? collect() : $project->tasks()->whereKey($taskIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $phaseIds = array_filter([
            ...array_column($changed, 'phaseId'), ...$tasks->pluck('phase_id')->all(),
        ], fn ($id): bool => $id !== null);
        $phases = $phaseIds === [] ? collect() : $project->phases()->whereKey($phaseIds)->reorder('id')->lockForUpdate()->get()->keyBy('id');

        $created = $updated = 0;
        foreach ($selections as $index => $selection) {
            ['activity' => $activity, 'phaseId' => $phaseId, 'taskId' => $taskId,
                'phaseChanged' => $phaseChanged, 'taskChanged' => $taskChanged] = $selection;
            $row = $rows[$index];
            if ($phaseChanged || $taskChanged) {
                $task = $tasks->get($taskId);
                if ($taskId !== null && ! $task) {
                    $this->unavailable("activities.{$index}.task_id");
                }
                if ($task) {
                    $currentPhase = $task->phase_id;
                    if ($taskChanged && (! array_key_exists('phase_id', $row) || (! $activity->exists && $phaseId === null))) {
                        $phaseId = $currentPhase;
                    }
                    if ($phaseId !== $currentPhase) {
                        $this->unavailable("activities.{$index}.phase_id");
                    }
                }

                $phase = $phases->get($phaseId);
                if ($phaseId !== null && (! $phase || ! $canReadPhase)) {
                    $this->unavailable("activities.{$index}.phase_id");
                }
                if ($phaseChanged || $phaseId !== $activity->phase_id || ($task && $taskChanged)) {
                    $activity->phase_id = $phaseId;
                    $activity->phase_name_snapshot = $phase?->name;
                }
                if ($taskChanged) {
                    $activity->task_id = $taskId;
                    $activity->task_title_snapshot = $task?->title;
                }
            }

            $activity->fill(Arr::only($row, ['description', 'quantity', 'unit', 'progress_percentage']) + [
                'quantity' => null, 'unit' => null, 'progress_percentage' => null,
            ]);
            if (! $activity->exists) {
                $created++;
            } elseif ($activity->isDirty()) {
                $updated++;
            } else {
                continue;
            }
            if (! $activity->save()) {
                throw new RuntimeException('Could not save report activity.');
            }
        }

        if ($removed->isNotEmpty()) {
            $report->activities()->whereKey($removed->modelKeys())->delete();
        }

        return [
            'changed' => $created + $updated + $removed->count() > 0,
            'previous_count' => $existing->count(), 'new_count' => count($rows),
            'created' => $created, 'updated' => $updated, 'removed' => $removed->count(),
        ];
    }

    private function reference(array $row, string $key, ?int $current): ?int
    {
        return array_key_exists($key, $row) ? (isset($row[$key]) ? (int) $row[$key] : null) : $current;
    }

    private function changed(array $row, string $key, ?int $current, ?string $snapshot): bool
    {
        return array_key_exists($key, $row)
            && ($this->reference($row, $key, $current) !== $current || ($current === null && $snapshot !== null));
    }

    private function hasRestrictedBinding(DailySiteReportActivity $activity, bool $canReadPhase, bool $canReadTask): bool
    {
        return (! $canReadPhase && ($activity->phase_id !== null || $activity->phase_name_snapshot !== null))
            || (! $canReadTask && ($activity->task_id !== null || $activity->task_title_snapshot !== null));
    }

    private function unavailable(string $path): never
    {
        throw ValidationException::withMessages([$path => 'The selected activity or reference is unavailable.']);
    }
}
