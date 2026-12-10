<?php

namespace Tests\Feature\Api\V1;

use App\Models\Company;
use App\Models\DailySiteReport;
use App\Models\DailySiteReportActivity;
use App\Models\DailySiteReportMaterial;
use App\Models\Material;
use App\Models\MaterialCategory;
use App\Models\MeasurementUnit;
use App\Models\Project;
use App\Models\ProjectPhase;
use App\Models\SitePhoto;
use App\Models\Task;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DailySiteReportFoundationTest extends TestCase
{
    use RefreshDatabase;

    public function test_activities_keep_decimal_precision_and_optional_links_without_changing_progress(): void
    {
        $company = Company::factory()->create();

        $this->withinCompany($company, function () use ($company): void {
            $report = $this->report($company);
            $phase = $this->phase($report->project, 'Foundations');
            $task = $this->task($report->project, $phase);
            $first = $report->activities()->make([
                'description' => 'Set formwork', 'quantity' => '12.345', 'unit' => 'm²', 'progress_percentage' => '75.25',
            ]);
            $first->phase()->associate($phase);
            $first->task()->associate($task);
            $first->save();
            $second = $report->activities()->make(['description' => 'Check formwork']);
            $second->task()->associate($task);
            $second->save();
            $unlinked = $report->activities()->create(['description' => 'Site walk']);

            $this->assertSame([$first->id, $second->id, $unlinked->id], $report->activities()->pluck('id')->all());
            $this->assertSame($company->id, $first->fresh()->company_id);
            $this->assertSame('12.345', $first->fresh()->quantity);
            $this->assertSame('75.25', $first->fresh()->progress_percentage);
            $this->assertTrue($first->report->is($report));
            $this->assertTrue($first->phase->is($phase));
            $this->assertTrue($first->task->is($task));
            $this->assertNull($unlinked->fresh()->phase_id);
            $this->assertNull($unlinked->fresh()->task_id);
            $this->assertNull($unlinked->fresh()->quantity);
            $this->assertNull($unlinked->fresh()->progress_percentage);
            $this->assertSame('0.00', $task->fresh()->progress_percentage);
            $this->assertSame('0.00', $phase->fresh()->progress_percentage);
            $this->assertSame(0, (int) $report->project->fresh()->progress_percentage);
        });
    }

    public function test_history_survives_reference_deletion_and_children_follow_the_report_lifecycle(): void
    {
        $company = Company::factory()->create();

        $this->withinCompany($company, function () use ($company): void {
            $report = $this->report($company);
            $phase = $this->phase($report->project, 'Foundations');
            $task = $this->task($report->project, $phase);
            $activity = $report->activities()->make(['description' => 'Set anchors']);
            $activity->phase()->associate($phase);
            $activity->task()->associate($task);
            $activity->phase_name_snapshot = $phase->name;
            $activity->task_title_snapshot = $task->title;
            $activity->save();
            $material = $this->material($company, $report->created_by);
            $usage = $this->usage($report, $material);
            $other = $this->material($company, $report->created_by, 'Washers');
            $secondUsage = $this->usage($report, $other);
            $this->assertSame([$usage->id, $secondUsage->id], $report->materials()->pluck('id')->all());
            $this->assertSame($company->id, $usage->fresh()->company_id);
            $this->assertSame('2.375', $usage->fresh()->quantity);
            $this->assertTrue($usage->report->is($report));

            $task->delete();
            $this->assertTrue($activity->fresh()->task->trashed());
            $task->forceDelete();
            $phase->delete();
            $activity->refresh();
            $this->assertNull($activity->task_id);
            $this->assertNull($activity->phase_id);
            $this->assertSame('Set anchors', $activity->description);
            $this->assertSame('Foundations', $activity->phase_name_snapshot);
            $this->assertSame('Fix anchors', $activity->task_title_snapshot);

            $material->update(['name' => 'Renamed anchors', 'measurement_unit_id' => $other->measurement_unit_id]);
            $other->measurementUnit->update(['symbol' => 'new-unit']);
            $material->delete();
            $usage->refresh();
            $this->assertTrue($usage->material->trashed());
            $this->assertSame('Anchors', $usage->material_name_snapshot);
            $this->assertSame('Anchors-unit', $usage->unit_snapshot);
            $this->assertDatabaseCount('project_inventories', 0);
            $this->assertDatabaseCount('inventory_transactions', 0);
            $this->assertDatabaseCount('material_consumptions', 0);

            $report->delete();
            $this->assertDatabaseHas('daily_site_report_activities', ['id' => $activity->id]);
            $this->assertDatabaseHas('daily_site_report_materials', ['id' => $usage->id]);
            $report->forceDelete();
            $this->assertDatabaseCount('daily_site_report_activities', 0);
            $this->assertDatabaseCount('daily_site_report_materials', 0);
        });
    }

    public function test_database_rejects_duplicate_material_rows_and_restricts_material_hard_deletion(): void
    {
        $company = Company::factory()->create();

        $this->withinCompany($company, function () use ($company): void {
            $report = $this->report($company);
            $material = $this->material($company, $report->created_by);
            $this->usage($report, $material);

            $this->assertConstraintFailure(fn () => $this->usage($report, $material), 'UNIQUE constraint failed: daily_site_report_materials.daily_site_report_id, daily_site_report_materials.material_id');
            $this->assertConstraintFailure(fn () => $material->forceDelete(), 'FOREIGN KEY constraint failed');
            $this->assertDatabaseHas('materials', ['id' => $material->id]);
            $this->assertDatabaseCount('daily_site_report_materials', 1);
        });
    }

    public function test_new_tables_have_scoped_read_and_reference_indexes(): void
    {
        $activityIndexes = collect(Schema::getIndexes('daily_site_report_activities'))->keyBy('name');
        $materialIndexes = collect(Schema::getIndexes('daily_site_report_materials'))->keyBy('name');

        $this->assertSame(['company_id', 'daily_site_report_id', 'id'], $activityIndexes['dsr_activities_company_report_order_index']['columns']);
        $this->assertSame(['daily_site_report_id'], $activityIndexes['dsr_activities_report_index']['columns']);
        $this->assertSame(['phase_id'], $activityIndexes['dsr_activities_phase_index']['columns']);
        $this->assertSame(['task_id'], $activityIndexes['dsr_activities_task_index']['columns']);
        $this->assertSame(['company_id', 'daily_site_report_id', 'id'], $materialIndexes['dsr_materials_company_report_order_index']['columns']);
        $this->assertSame(['material_id'], $materialIndexes['dsr_materials_material_index']['columns']);
        $this->assertSame(['daily_site_report_id', 'material_id'], $materialIndexes['dsr_materials_report_material_unique']['columns']);
        $this->assertTrue($materialIndexes['dsr_materials_report_material_unique']['unique']);
    }

    public function test_references_and_snapshots_require_explicit_assignment(): void
    {
        $activity = new DailySiteReportActivity([
            'company_id' => 1, 'daily_site_report_id' => 2, 'phase_id' => 3, 'task_id' => 4,
            'phase_name_snapshot' => 'Injected phase', 'task_title_snapshot' => 'Injected task',
            'description' => 'Measured work',
        ]);
        $material = new DailySiteReportMaterial([
            'company_id' => 1, 'daily_site_report_id' => 2, 'material_id' => 3,
            'material_name_snapshot' => 'Injected material', 'unit_snapshot' => 'Injected unit',
            'quantity' => '2.375',
        ]);

        $this->assertSame(['description' => 'Measured work'], $activity->getAttributes());
        $this->assertSame(['quantity' => '2.375'], $material->getAttributes());
    }

    public function test_report_fields_and_workforce_hours_preserve_decimal_and_null_semantics(): void
    {
        $company = Company::factory()->create();

        $this->withinCompany($company, function () use ($company): void {
            $report = $this->report($company);
            $this->assertNull($report->fresh()->temperature);
            $this->assertNull($report->fresh()->safety_notes);
            $this->assertNull($report->fresh()->visitor_notes);
            $report->update(['temperature' => '-7.5', 'safety_notes' => 'Barrier inspected', 'visitor_notes' => null]);
            $report->refresh();
            $this->assertSame('-7.5', $report->temperature);
            $this->assertSame('Barrier inspected', $report->safety_notes);
            $this->assertNull($report->visitor_notes);
            $this->assertSame(35, $report->progress_percentage);

            $unknown = $report->workers()->create(['worker_type' => 'mason', 'workers_present' => 2]);
            $zero = $report->workers()->create(['worker_type' => 'helper', 'workers_present' => 1, 'hours' => 0]);
            $known = $report->workers()->create(['worker_type' => 'electrician', 'workers_present' => 1, 'hours' => '7.25']);
            $this->assertNull($unknown->fresh()->hours);
            $this->assertSame('0.00', $zero->fresh()->hours);
            $this->assertSame('7.25', $known->fresh()->hours);
            $this->assertSame(4, $report->fresh()->total_workers_present);
            $this->assertConstraintFailure(
                fn () => $report->workers()->create(['worker_type' => 'mason', 'workers_present' => 1]),
                'UNIQUE constraint failed: daily_site_report_workers.daily_site_report_id, daily_site_report_workers.worker_type',
            );
        });
    }

    public function test_tenant_scope_filters_children_and_historical_references_even_if_raw_rows_are_misaligned(): void
    {
        $company = Company::factory()->create();
        $foreign = Company::factory()->create();
        [$foreignPhase, $foreignTask, $foreignMaterial] = $this->withinCompany($foreign, function () use ($foreign): array {
            $report = $this->report($foreign);
            $phase = $this->phase($report->project, 'Foreign phase');

            return [$phase, $this->task($report->project, $phase), $this->material($foreign, $report->created_by)];
        });

        $this->withinCompany($company, function () use ($company, $foreign, $foreignPhase, $foreignTask, $foreignMaterial): void {
            $report = $this->report($company);
            $activity = $report->activities()->create(['description' => 'Own row']);
            $usage = $this->usage($report, $this->material($company, $report->created_by));
            $foreignActivity = DB::table('daily_site_report_activities')->insertGetId([
                'company_id' => $foreign->id, 'daily_site_report_id' => $report->id, 'description' => 'Foreign row',
            ]);
            $foreignUsage = DB::table('daily_site_report_materials')->insertGetId([
                'company_id' => $foreign->id, 'daily_site_report_id' => $report->id, 'material_id' => $foreignMaterial->id,
                'quantity' => 1, 'material_name_snapshot' => 'Foreign material', 'unit_snapshot' => 'unit',
            ]);

            $this->assertNull(DailySiteReportActivity::find($foreignActivity));
            $this->assertNull(DailySiteReportMaterial::find($foreignUsage));
            $this->assertSame([$activity->id], $report->activities()->pluck('id')->all());
            $this->assertSame([$usage->id], $report->materials()->pluck('id')->all());

            DB::table('daily_site_report_activities')->where('id', $activity->id)->update([
                'phase_id' => $foreignPhase->id, 'task_id' => $foreignTask->id,
            ]);
            DB::table('daily_site_report_materials')->where('id', $foreignUsage)->delete();
            DB::table('daily_site_report_materials')->where('id', $usage->id)->update(['material_id' => $foreignMaterial->id]);

            $this->assertNull($activity->fresh()->phase);
            $this->assertNull($activity->fresh()->task);
            $this->assertNull($usage->fresh()->material);
            $this->withinCompany($foreign, function () use ($foreignActivity): void {
                $this->assertNull(DailySiteReportActivity::findOrFail($foreignActivity)->report);
            });
        });
    }

    #[DataProvider('childModels')]
    public function test_child_queries_fail_closed_without_tenant_context(string $model): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Tenant context has not been established.');

        $model::query()->get();
    }

    #[DataProvider('childModels')]
    public function test_child_saves_fail_closed_without_tenant_context(string $model): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Tenant context has not been established.');

        (new $model)->save();
    }

    public static function childModels(): array
    {
        return [[DailySiteReportActivity::class], [DailySiteReportMaterial::class]];
    }

    public function test_additive_upgrade_and_rollback_preserve_legacy_report_workers_and_photo_links(): void
    {
        $connection = DB::connection();
        $this->assertSame('sqlite', $connection->getDriverName());
        $this->assertSame(':memory:', $connection->getDatabaseName());
        $activityConnection = config('activitylog.database_connection');
        config(['database.connections.s542_upgrade' => config('database.connections.sqlite')]);
        $migrator = app(Migrator::class);
        $paths = $migrator->getMigrationFiles(database_path('migrations'));
        $first = '2026_12_10_090000_add_structured_fields_to_daily_site_reports';
        $legacy = array_filter($paths, fn (string $name): bool => $name < $first, ARRAY_FILTER_USE_KEY);
        $added = array_intersect_key($paths, array_flip([
            $first,
            '2026_12_10_090100_create_daily_site_report_activities_table',
            '2026_12_10_090200_create_daily_site_report_materials_table',
        ]));
        $this->assertCount(3, $added);

        try {
            $migrator->usingConnection('s542_upgrade', function () use ($connection, $migrator, $legacy, $added): void {
                Schema::clearResolvedInstance('db.schema');
                $upgrade = DB::connection();
                $this->assertSame('sqlite', $upgrade->getDriverName());
                $this->assertSame('s542_upgrade', $upgrade->getName());
                $this->assertSame(':memory:', $upgrade->getDatabaseName());
                $this->assertNotSame($connection->getPdo(), $upgrade->getPdo());
                $this->assertSame('', $upgrade->getPdo()->query('PRAGMA database_list')->fetch(PDO::FETCH_ASSOC)['file']);
                $this->assertSame(1, (int) $upgrade->getPdo()->query('PRAGMA foreign_keys')->fetchColumn());
                config(['activitylog.database_connection' => $upgrade->getName()]);

                $migrator->getRepository()->createRepository();
                $migrator->run(array_values($legacy));
                $company = Company::factory()->create();

                $this->withinCompany($company, function () use ($company, $migrator, $added): void {
                    $report = $this->report($company);
                    $worker = $report->workers()->create(['worker_type' => 'mason', 'workers_present' => 4]);
                    $photo = SitePhoto::forceCreate([
                        'company_id' => $company->id, 'project_id' => $report->project_id, 'daily_site_report_id' => $report->id,
                        'uploaded_by' => $report->created_by, 'photo_date' => '2026-12-10', 'time_category' => 'morning',
                        'original_filename' => 'fixture.png', 'stored_filename' => 'fixture.png', 'storage_disk' => 'local',
                        'storage_path' => 'test/fixture.png', 'mime_type' => 'image/png', 'file_size' => 1,
                    ]);
                    $legacyReport = $report->fresh()->getRawOriginal();
                    $legacyWorker = $worker->fresh()->getRawOriginal();

                    $migrator->run(array_values($added));
                    $upgraded = $report->fresh();
                    $this->assertSame($legacyReport + ['temperature' => null, 'safety_notes' => null, 'visitor_notes' => null], $upgraded->getRawOriginal());
                    $this->assertSame($legacyWorker + ['hours' => null], $worker->fresh()->getRawOriginal());
                    $this->assertTrue($upgraded->sitePhotos()->sole()->is($photo));
                    $this->assertConstraintFailure(
                        fn () => $this->report($company, $report->project, $legacyReport['report_date']),
                        'UNIQUE constraint failed: daily_site_reports.project_id, daily_site_reports.active_report_date',
                    );

                    $upgraded->activities()->create(['description' => 'Disposable rollback row']);
                    $this->usage($upgraded, $this->material($company, $report->created_by));
                    $this->assertSame(array_reverse(array_values($added)), $migrator->rollback(array_values($added)));
                    $this->assertFalse(Schema::hasTable('daily_site_report_materials'));
                    $this->assertFalse(Schema::hasTable('daily_site_report_activities'));
                    $this->assertSame($legacyReport, $report->fresh()->getRawOriginal());
                    $this->assertSame($legacyWorker, $worker->fresh()->getRawOriginal());
                    $this->assertTrue($report->fresh()->sitePhotos()->sole()->is($photo));
                    $this->assertConstraintFailure(
                        fn () => $this->report($company, $report->project, $legacyReport['report_date']),
                        'UNIQUE constraint failed: daily_site_reports.project_id, daily_site_reports.active_report_date',
                    );
                });
            });
        } finally {
            config(['activitylog.database_connection' => $activityConnection]);
            Schema::clearResolvedInstance('db.schema');
            DB::purge('s542_upgrade');
        }
    }

    private function report(Company $company, ?Project $project = null, string $date = '2026-12-10'): DailySiteReport
    {
        $project ??= Project::factory()->for($company)->create();

        return DailySiteReport::factory()->for($company)->for($project)->create([
            'created_by' => $project->created_by, 'report_date' => $date, 'progress_percentage' => 35, 'total_workers_present' => 4,
        ]);
    }

    private function task(Project $project, ProjectPhase $phase): Task
    {
        return Task::forceCreate([
            'project_id' => $project->id, 'phase_id' => $phase->id, 'created_by' => $project->created_by,
            'title' => 'Fix anchors', 'position' => 1,
        ]);
    }

    private function phase(Project $project, string $name): ProjectPhase
    {
        $phase = $project->phases()->make(['name' => $name]);
        $phase->sequence = 1;
        $phase->save();

        return $phase;
    }

    private function material(Company $company, int $creatorId, string $name = 'Anchors'): Material
    {
        $category = MaterialCategory::forceCreate(['name' => $name.' category', 'created_by' => $creatorId]);
        $unit = MeasurementUnit::forceCreate([
            'company_id' => $company->id, 'name' => $name.' unit', 'symbol' => $name.'-unit', 'unit_type' => 'count',
        ]);

        return Material::forceCreate([
            'name' => $name, 'code' => $name, 'material_category_id' => $category->id,
            'measurement_unit_id' => $unit->id, 'created_by' => $creatorId,
        ]);
    }

    private function usage(DailySiteReport $report, Material $material): DailySiteReportMaterial
    {
        $usage = $report->materials()->make(['quantity' => '2.375']);
        $usage->material()->associate($material);
        $usage->material_name_snapshot = $material->name;
        $usage->unit_snapshot = $material->measurementUnit->symbol;
        $usage->save();

        return $usage;
    }

    private function assertConstraintFailure(callable $write, string $message): void
    {
        try {
            $write();
            $this->fail('The database accepted a write that violates a constraint.');
        } catch (QueryException $exception) {
            $this->assertSame('23000', $exception->errorInfo[0]);
            $this->assertSame($message, $exception->errorInfo[2]);
        }
    }
}
