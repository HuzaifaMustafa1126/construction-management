<?php

namespace Tests\Feature\Api\V1;

use App\Models\Company;
use App\Models\DailySiteReport;
use App\Models\Project;
use App\Models\SitePhoto;
use App\Models\User;
use App\Services\DailySiteReportPdfData;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

class DailySiteReportPdfFoundationTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Project $project;

    private User $admin;

    private DailySiteReport $report;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = Company::factory()->create([
            'name' => 'Synthetic report company', 'logo' => 'https://invalid.example/logo.png',
            'address' => 'Private contact address',
        ]);
        $this->admin = $this->actor('company_admin');
        $this->project = $this->withinCompany($this->company, fn () => Project::factory()->for($this->company)
            ->create(['created_by' => $this->admin->id]));
        $this->report = $this->withinCompany($this->company, fn () => DailySiteReport::factory()->for($this->company)
            ->for($this->project)->create([
                'created_by' => $this->admin->id, 'status' => 'approved', 'is_client_visible' => false,
                'title' => 'Synthetic report', 'work_completed' => 'Completed', 'work_in_progress' => 'Ongoing',
                'weather_conditions' => 'Clear', 'temperature' => '25.5', 'progress_percentage' => 25,
                'issues' => 'Private issues', 'delays' => 'Private delays', 'delay_reason' => 'Private reason',
                'general_notes' => 'Private general notes', 'safety_notes' => 'Private safety', 'visitor_notes' => 'Private visitors',
                'submitted_by' => $this->admin->id, 'submitted_at' => now(),
                'reviewed_by' => $this->admin->id, 'reviewed_at' => now(), 'review_notes' => 'Private review',
                'total_workers_present' => 5,
            ]));
    }

    public function test_export_scope_account_and_internal_eligibility(): void
    {
        $assigned = $this->actor('site_supervisor', true);
        $unassigned = $this->actor('site_supervisor');
        $worker = $this->actor('worker', true);
        $suspended = $this->actor('site_supervisor', true);
        $suspended->update(['status' => 'Suspended']);
        $this->assertSame('approved', $this->projectData($this->admin)['report']['status']);
        $this->assertSame($this->report->id, $this->projectData($assigned)['report']['id']);
        $this->denied(null, 401);
        $this->denied($unassigned, 404);
        $this->denied($worker, 403);
        $this->denied($suspended, 403);
        $other = $this->withinCompany($this->company, fn () => Project::factory()->for($this->company)
            ->create(['created_by' => $this->admin->id]));
        $this->denied($this->admin, 404, projectId: $other->id);
        $foreign = Company::factory()->create();
        $foreignAdmin = User::factory()->for($foreign)->create(['status' => User::STATUS_ACTIVE]);
        $foreignProject = $this->withinCompany($foreign, fn () => Project::factory()->for($foreign)
            ->create(['created_by' => $foreignAdmin->id]));
        $foreignReport = $this->withinCompany($foreign, fn () => DailySiteReport::factory()->for($foreign)
            ->for($foreignProject)->create(['created_by' => $foreignAdmin->id, 'status' => 'approved']));
        $this->denied($this->admin, 404, projectId: $foreignProject->id, reportId: $foreignReport->id);
        $this->denied($this->admin, 404, reportId: $foreignReport->id);
        foreach (['draft', 'submitted', 'changes_required'] as $status) {
            $this->state(['status' => $status]);
            $this->denied($this->admin, 409);
        }
        $this->state(['status' => 'approved', 'is_client_visible' => true]);
        $this->assertSame('approved', $this->projectData($this->admin)['report']['status']);
        $this->withinCompany($this->company, fn () => $this->report->delete());
        $this->denied($this->admin, 404);
    }

    public function test_client_and_mixed_roles_require_assignment_and_publication_and_receive_exact_allowlist(): void
    {
        $client = $this->actor('client', true);
        $mixed = $this->actor('company_admin', true);
        $this->grantRole($mixed, 'client');
        $unassigned = $this->actor('company_admin');
        $this->grantRole($unassigned, 'client');
        foreach ([$client, $mixed] as $actor) {
            $this->denied($actor, 404);
            foreach (['draft', 'submitted', 'changes_required'] as $status) {
                $this->state(['status' => $status, 'is_client_visible' => true]);
                $this->denied($actor, 404);
            }
            $this->state(['status' => 'approved', 'is_client_visible' => false]);
        }
        $this->children();
        $this->state(['is_client_visible' => true]);
        $this->denied($unassigned, 404);
        $data = $this->projectData($client);
        $this->assertSame($data, $this->projectData($mixed));
        $this->assertSame(['name' => 'Synthetic report company'], $data['company']);
        $this->assertSame(['name', 'code'], array_keys($data['project']));
        $this->assertSame([
            'id', 'title', 'weather_conditions', 'temperature', 'work_completed', 'work_in_progress',
            'total_workers_present', 'progress_percentage', 'status', 'report_date',
        ], array_keys($data['report']));
        $this->assertSame(['worker_type', 'workers_present'], array_keys($data['workers'][0]));
        $this->assertArrayNotHasKey('activities', $data);
        $this->assertArrayNotHasKey('materials', $data);
        $this->assertSame([$this->photo('approved', true)->id], $this->projectData($mixed)['photo_ids']);
        DB::table('companies')->where('id', $this->company->id)->update(['logo' => 'C:/untrusted/synthetic.png']);
        $this->assertSame(['name' => 'Synthetic report company'], $this->projectData($mixed)['company']);
        $this->assertArrayNotHasKey('logo', $this->projectData($this->admin)['company']);
    }

    public function test_internal_projection_preserves_snapshots_exact_hours_and_restricted_sections(): void
    {
        $this->children();
        $data = $this->projectData($this->admin);
        $this->assertSame('Private contact address', $data['company']['address']);
        $this->assertArrayNotHasKey('logo', $data['company']);
        $this->assertSame('25.5', $data['report']['temperature']);
        $this->assertSame('Private review', $data['report']['review_notes']);
        $this->assertSame($this->admin->name, $data['report']['reviewer_name']);
        $this->assertSame('Private safety', $data['report']['safety_notes']);
        $this->assertSame('Private visitors', $data['report']['visitor_notes']);
        $this->assertSame('6.25', $data['workers'][0]['hours']);
        $this->assertSame('12.50', $data['workers'][0]['man_hours']);
        $this->assertSame('24.50', $data['report']['total_man_hours']);
        $this->assertSame('Historical phase', $data['activities'][0]['phase_name_snapshot']);
        $this->assertSame('Historical task', $data['activities'][0]['task_title_snapshot']);
        $this->assertSame('1.125', $data['activities'][0]['quantity']);
        $this->assertSame('Historical cement', $data['materials'][0]['material_name_snapshot']);
        $this->assertSame('bag', $data['materials'][0]['unit_snapshot']);
        $this->assertSame('2.125', $data['materials'][0]['quantity']);

        $restricted = $this->actor('pdf_test_report_viewer', true);
        $role = $this->grantRole($restricted, 'pdf_test_report_viewer');
        $role->syncPermissions(['daily_reports.view']);
        $limited = $this->projectData($restricted);
        $this->assertSame(['name' => 'Synthetic report company'], $limited['company']);
        $this->assertArrayNotHasKey('materials', $limited);
        $this->assertArrayNotHasKey('photo_ids', $limited);
        $this->assertSame(['description', 'quantity', 'unit', 'progress_percentage'], array_keys($limited['activities'][0]));
        $this->assertSame('24.50', $limited['report']['total_man_hours']);

        DB::table('daily_site_report_workers')->where('worker_type', 'helper')->update(['hours' => null]);
        $unknown = $this->projectData($this->admin);
        $this->assertNull($unknown['workers'][1]['hours']);
        $this->assertNull($unknown['workers'][1]['man_hours']);
        $this->assertNull($unknown['report']['total_man_hours']);
        DB::table('daily_site_report_workers')->where('worker_type', 'helper')->update(['workers_present' => 0]);
        $this->assertSame('12.50', $this->projectData($this->admin)['report']['total_man_hours']);
        DB::table('daily_site_report_workers')->where('daily_site_report_id', $this->report->id)->delete();
        $empty = $this->projectData($this->admin);
        $this->assertSame([], $empty['workers']);
        $this->assertNull($empty['report']['total_man_hours']);
    }

    public function test_photo_references_are_scoped_and_projection_does_not_mutate_records(): void
    {
        $client = $this->actor('client', true);
        $this->children();
        $this->state(['is_client_visible' => true]);
        $ready = $this->photo('approved', true);
        $hidden = $this->photo('approved', false);
        $pending = $this->photo('pending', false);
        $rejected = $this->photo('rejected', false);
        $deleted = $this->photo('approved', true);
        $this->withinCompany($this->company, fn () => $deleted->delete());
        $unlinked = $this->photo('approved', true);
        DB::table('site_photos')->where('id', $unlinked->id)->update(['daily_site_report_id' => null]);
        $other = $this->withinCompany($this->company, fn () => Project::factory()->for($this->company)
            ->create(['created_by' => $this->admin->id]));
        $mislinked = $this->photo('approved', true);
        DB::table('site_photos')->where('id', $mislinked->id)->update(['project_id' => $other->id]);
        $tables = ['companies', 'projects', 'daily_site_reports', 'daily_site_report_workers',
            'daily_site_report_activities', 'daily_site_report_materials', 'site_photos',
            'site_photo_derivatives', 'jobs', 'activity_log', 'project_inventories', 'inventory_transactions'];
        $snapshot = fn () => array_map(fn ($table) => DB::table($table)->get()->toJson(), $tables);
        $before = $snapshot();
        $this->assertSame([$ready->id, $hidden->id, $pending->id, $rejected->id], $this->projectData($this->admin)['photo_ids']);
        $this->assertSame([$ready->id], $this->projectData($client)['photo_ids']);
        config(['daily_site_report_pdf.limits.photos' => 1]);
        $this->denied($this->admin, 422);
        $this->assertSame([$ready->id], $this->projectData($client)['photo_ids']);
        $this->assertSame($before, $snapshot());
    }

    private function children(): void
    {
        $this->withinCompany($this->company, function () {
            foreach ([['mason', 2, '6.25'], ['helper', 3, '4.00']] as [$trade, $count, $hours]) {
                $this->report->workers()->create(['worker_type' => $trade, 'workers_present' => $count, 'hours' => $hours]);
            }
            $this->report->activities()->forceCreate([
                'description' => 'Historical work', 'quantity' => '1.125', 'unit' => 'm',
                'progress_percentage' => '25.50', 'phase_name_snapshot' => 'Historical phase', 'task_title_snapshot' => 'Historical task',
            ]);
            $unit = DB::table('measurement_units')->insertGetId(['company_id' => $this->company->id, 'name' => 'Current unit', 'symbol' => 'kg', 'unit_type' => 'count']);
            $category = DB::table('material_categories')->insertGetId(['company_id' => $this->company->id, 'name' => 'Supplies', 'created_by' => $this->admin->id]);
            $material = DB::table('materials')->insertGetId(['company_id' => $this->company->id, 'name' => 'Current cement', 'code' => 'CEM', 'material_category_id' => $category, 'measurement_unit_id' => $unit, 'created_by' => $this->admin->id]);
            $this->report->materials()->forceCreate(['material_id' => $material, 'material_name_snapshot' => 'Historical cement', 'unit_snapshot' => 'bag', 'quantity' => '2.125']);
        });
    }

    private function photo(string $status, bool $visible): SitePhoto
    {
        return $this->withinCompany($this->company, fn () => SitePhoto::forceCreate([
            'project_id' => $this->project->id, 'daily_site_report_id' => $this->report->id,
            'uploaded_by' => $this->admin->id, 'photo_date' => '2026-01-01', 'time_category' => 'morning',
            'original_filename' => 'synthetic.png', 'stored_filename' => 'synthetic.png',
            'storage_disk' => 'local', 'storage_path' => 'never-open-'.bin2hex(random_bytes(12)).'.png',
            'mime_type' => 'image/png', 'file_size' => 1, 'approval_status' => $status,
            'is_client_visible' => $visible,
        ]));
    }

    private function actor(string $role, bool $assigned = false): User
    {
        $actor = User::factory()->for($this->company)->create(['status' => User::STATUS_ACTIVE]);
        $this->grantRole($actor, $role);
        if ($assigned) {
            $this->project->members()->attach($actor->id, [
                'company_id' => $this->company->id, 'assignment_type' => $role === 'client' ? 'client' : 'member',
                'assigned_by' => $this->admin->id, 'assigned_at' => now(),
            ]);
        }

        return $actor;
    }

    private function state(array $attributes): void
    {
        DB::table('daily_site_reports')->where('id', $this->report->id)->update($attributes);
    }

    private function projectData(?User $actor, ?int $projectId = null, ?int $reportId = null): array
    {
        setPermissionsTeamId($this->company->id);
        $actor?->unsetRelation('roles')->unsetRelation('permissions');
        try {
            return $this->withinCompany($this->company, fn () => app(DailySiteReportPdfData::class)
                ->build($actor, $projectId ?? $this->project->id, $reportId ?? $this->report->id));
        } finally {
            setPermissionsTeamId(null);
        }
    }

    private function denied(?User $actor, int $status, ?int $projectId = null, ?int $reportId = null): void
    {
        try {
            $this->projectData($actor, $projectId, $reportId);
            $this->fail('Export should have been denied.');
        } catch (HttpExceptionInterface $exception) {
            $this->assertSame($status, $exception->getStatusCode());
        }
    }
}
