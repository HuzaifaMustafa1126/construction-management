<?php

namespace App\Services;

use App\Models\Company;
use App\Models\DailySiteReport;
use App\Models\Project;
use App\Models\User;
use App\Support\Authorization\SiteReportingProjectAccess;
use App\Support\Tenancy\TenantContext;

class DailySiteReportPdfAuthorization
{
    public function __construct(private readonly TenantContext $tenant) {}

    /** Report resources are built only after the request's project and tenant scope has been applied. */
    public static function availableForScopedReport(?User $actor, DailySiteReport $report): bool
    {
        return $report->status === 'approved'
            && DailySiteReportPdfProcess::available()
            && $actor?->isActive()
            && (int) $actor->company_id === (int) $report->company_id
            && (int) getPermissionsTeamId() === (int) $report->company_id
            && $actor->can('daily_reports.view')
            && (! $actor->hasRole('client') || $report->is_client_visible);
    }

    public function authorize(?User $actor, int $projectId, int $reportId): DailySiteReport
    {
        abort_if($actor === null, 401, 'Unauthenticated.');
        abort_unless($actor->exists && ! $actor->trashed() && $actor->isActive()
            && $this->tenant->hasCompany()
            && (int) $actor->company_id === $this->tenant->companyId()
            && (int) getPermissionsTeamId() === $this->tenant->companyId(), 403, 'Account access is unavailable.');

        $companyId = $this->tenant->companyId();
        abort_unless(Company::query()->useWritePdo()->whereKey($companyId)
            ->where('status', Company::STATUS_ACTIVE)->exists(), 403, 'Company access is unavailable.');
        abort_unless($actor->can('daily_reports.view'), 403, 'You do not have permission to perform this action.');

        $project = Project::query()->useWritePdo()->forCompany($companyId)->find($projectId);
        $client = $actor->hasRole('client');
        abort_unless($project && $actor->can('view', $project)
            && (! $client || SiteReportingProjectAccess::isAssigned($actor, $project)), 404, 'Daily site report not found.');

        $report = DailySiteReport::query()->useWritePdo()->forCompany($companyId)
            ->where('project_id', $project->id)->find($reportId);
        if ($client && $report && ($report->status !== 'approved' || ! $report->is_client_visible)) {
            abort(404, 'Daily site report not found.');
        }
        $report?->setRelation('project', $project);
        abort_unless($report && $actor->can('view', $report), 404, 'Daily site report not found.');
        abort_unless($report->status === 'approved', 409, 'Only approved daily site reports can be exported.');

        return $report;
    }
}
