<?php

namespace App\Services;

use App\Models\DailySiteReport;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Spatie\Activitylog\Models\Activity;

class DailySiteReportHistoryService
{
    public const LABELS = [
        'site_report.created' => 'Created',
        'site_report.updated' => 'Updated',
        'site_report.submitted' => 'Submitted',
        'site_report.changes_requested' => 'Changes requested',
        'site_report.approved' => 'Approved',
        'site_report.visibility_changed' => 'Visibility updated',
    ];

    public function paginate(DailySiteReport $report, int $perPage): LengthAwarePaginator
    {
        $query = Activity::query()->inLog('site_reports')->forSubject($report)
            ->whereIn('event', array_keys(self::LABELS));
        $sqlite = $query->getConnection()->getDriverName() === 'sqlite';

        foreach (['company_id' => $report->company_id, 'project_id' => $report->project_id, 'report_id' => $report->id] as $key => $id) {
            $path = '$.'.$key;
            // Reject arrays, booleans, strings and malformed legacy metadata before matching IDs.
            if ($sqlite) {
                $json = 'case when json_valid(properties) then properties else null end';
                $query->whereRaw("json_type($json, ?) = 'integer' and json_extract($json, ?) = ?", [$path, $path, $id]);
            } else {
                $query->whereRaw("json_type(json_extract(properties, ?)) = 'INTEGER' and json_extract(properties, ?) = ?", [$path, $path, $id]);
            }
        }

        $page = $query->orderByDesc('created_at')->orderByDesc('id')->paginate($perPage)->withQueryString();
        $userType = (new User)->getMorphClass();
        $actorIds = $page->getCollection()->where('causer_type', $userType)->pluck('causer_id')->filter()->unique();
        $actors = $actorIds->isEmpty() ? collect() : User::query()
            ->where('company_id', $report->company_id)->whereKey($actorIds->all())->get(['id', 'name'])->keyBy('id');

        foreach ($page->getCollection() as $event) {
            $event->setRelation('causer', $event->causer_type === $userType ? $actors->get($event->causer_id) : null);
        }

        return $page;
    }
}
