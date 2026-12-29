<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CompanyDocumentSetting;
use App\Models\User;
use App\Services\CompanyDocumentSettingsService;
use App\Services\DocumentTemplateRegistry;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class CompanyTest extends TestCase
{
    use RefreshDatabase;

    public function test_managed_company_logo_upload_validation_isolation_and_retirement(): void
    {
        Storage::fake('local');
        $url = '/api/v1/company/logo';
        $company = Company::factory()->create(['logo' => 'https://invalid.example/old.png']);
        $admin = User::factory()->for($company)->create(['status' => User::STATUS_ACTIVE]);
        $this->grantRole($admin, 'company_admin');
        $this->actingAs($admin);
        $this->getJson($url)->assertNotFound();
        $this->getJson('/api/v1/company')->assertJsonPath('data.logo', 'https://invalid.example/old.png');
        $file = fn () => UploadedFile::fake()->image('brand.png', 1200, 300);
        $this->postJson($url, ['company_id' => $company->id, 'logo' => $file()])->assertUnprocessable();
        $this->postJson($url, ['logo' => $file()])->assertOk()->assertJsonPath('data.logo.width', 512)
            ->assertJsonPath('data.logo.height', 128)->assertJsonPath('data.logo.mime_type', 'image/png');
        $first = $this->getJson($url)->assertOk()->assertHeader('Content-Type', 'image/png')
            ->assertHeader('X-Content-Type-Options', 'nosniff')->getContent();
        $this->assertSame(IMAGETYPE_PNG, getimagesizefromstring($first)[2]);
        $ref = $company->refresh()->logo;
        $this->getJson('/api/v1/company')->assertOk()->assertJsonPath('data.logo', null);
        $this->patchJson('/api/v1/company', ['logo' => $ref])->assertUnprocessable();
        $this->patchJson('/api/v1/company', ['logo' => null, 'city' => 'Synthetic City'])->assertOk();
        $this->assertSame($ref, $company->refresh()->logo);
        $this->assertStringNotContainsString($ref, $company->toJson());
        $this->assertSame('Synthetic City', $company->city);

        foreach ([
            UploadedFile::fake()->createWithContent('truncated.png', substr($first, 0, -12)),
            UploadedFile::fake()->createWithContent('wrapped.png', $first.'trailing data'),
            'https://invalid.example/file.png', UploadedFile::fake()->createWithContent('fake.png', '<?php echo 1;'),
            UploadedFile::fake()->createWithContent('mark.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>'),
            UploadedFile::fake()->image('tall.png', 10, 2049), UploadedFile::fake()->image('wide.jpg', 2049, 10),
            UploadedFile::fake()->image('big.png')->size(2049), UploadedFile::fake()->image('mark.gif'),
        ] as $invalid) {
            $this->postJson($url, ['logo' => $invalid])->assertUnprocessable()->assertJsonValidationErrors('logo');
        }
        $this->assertSame($first, $this->getJson($url)->assertOk()->getContent());

        $other = Company::factory()->create(['logo' => $ref]);
        $otherAdmin = User::factory()->for($other)->create(['status' => User::STATUS_ACTIVE]);
        $this->grantRole($otherAdmin, 'company_admin');
        $this->actingAs($otherAdmin)->getJson($url)->assertNotFound();
        $this->deleteJson($url)->assertOk();
        $this->actingAs($admin);
        $this->assertSame($first, $this->getJson($url)->assertOk()->getContent());
        $folder = "companies/{$company->id}/branding/logos";
        $disk = Storage::disk('local');
        $disk->put("companies/{$company->id}/projects/1/site-photos/keep.jpg", 'sentinel');

        DB::unprepared("CREATE TEMP TRIGGER fail_logo_log BEFORE INSERT ON activity_log
            WHEN NEW.event = 'company.logo_replaced' BEGIN SELECT RAISE(ABORT, 'Synthetic failure'); END");
        try {
            $this->postJson($url, ['logo' => $file()])->assertInternalServerError();
        } finally {
            DB::unprepared('DROP TRIGGER fail_logo_log');
        }
        $this->assertSame($ref, $company->refresh()->logo);
        $this->assertSame($first, $this->getJson($url)->assertOk()->getContent());
        $this->assertCount(1, $disk->files($folder));

        foreach (['jpeg', 'webp'] as $suffix) {
            $this->postJson($url, ['logo' => UploadedFile::fake()->image("new.{$suffix}", 45, 90)])->assertOk()
                ->assertJsonPath('data.logo.width', 45)->assertJsonPath('data.logo.height', 90);
            $this->assertSame(IMAGETYPE_PNG, getimagesizefromstring($this->getJson($url)->assertOk()->getContent())[2]);
            $this->assertCount(1, $disk->files($folder));
        }
        $this->deleteJson($url)->assertOk()->assertJsonPath('data.has_logo', false);
        $this->deleteJson($url)->assertOk();
        $this->getJson($url)->assertNotFound();
        $this->assertNull($company->refresh()->logo);
        $this->assertSame([], $disk->files($folder));
        $this->assertSame('sentinel', $disk->get("companies/{$company->id}/projects/1/site-photos/keep.jpg"));
        $logs = DB::table('activity_log')->where('event', 'like', 'company.logo_%')->orderBy('id')->get();
        $this->assertSame(['company.logo_uploaded', 'company.logo_replaced', 'company.logo_replaced', 'company.logo_removed'], $logs->pluck('event')->all());
        foreach ($logs as $log) {
            $this->assertSame($admin->id, (int) $log->causer_id);
            $this->assertSame($company->id, (int) $log->subject_id);
            $this->assertSame($company->id, json_decode($log->properties, true)['company_id']);
        }

        $staff = User::factory()->for($company)->create(['status' => User::STATUS_ACTIVE]);
        $this->actingAs($staff)->getJson($url)->assertForbidden();
        $this->postJson($url, ['logo' => $file()])->assertForbidden();
        $this->grantRole($admin, 'client');
        $admin->unsetRelation('roles')->unsetRelation('permissions');
        $this->actingAs($admin)->getJson($url)->assertForbidden();
        $this->postJson($url, ['logo' => $file()])->assertForbidden();
        $this->deleteJson($url)->assertForbidden();
    }

    public function test_document_settings_api_authorizes_validates_and_preserves_revision_and_audit_history(): void
    {
        $url = '/api/v1/company/document-settings/daily_site_report';
        $company = Company::factory()->create();
        $owner = User::factory()->for($company)->create(['status' => User::STATUS_ACTIVE]);
        $this->grantRole($owner, 'company_admin');
        $other = User::factory()->for(Company::factory())->create(['status' => User::STATUS_ACTIVE]);
        $this->grantRole($other, 'company_admin');

        $this->actingAs($owner);
        $defaults = $this->getJson($url)->assertOk()->assertHeader('ETag', '"0"')
            ->assertJsonPath('data.revision', 0)
            ->assertJsonPath('data.mandatory_sections', ['report_identity', 'project_information', 'work_summary'])->json('data');
        $this->assertSame([1, 2], $defaults['options']['photographs.columns']);
        $this->assertSame($defaults['defaults'], $defaults['settings']);
        $this->assertDatabaseCount('company_document_settings', 0);

        $input = array_intersect_key($defaults, array_flip(['settings', 'template_id', 'schema_version']));
        $input['settings']['branding']['primary_color'] = '#aabbcc';
        $match = ['If-Match' => '"0"'];
        $this->putJson($url, $input)->assertStatus(428);
        $this->deleteJson($url)->assertStatus(428);
        foreach (['0', 'W/"0"', '*', '"0", "1"', '"999999999999999999999999"'] as $header) {
            $this->putJson($url, $input, ['If-Match' => $header])->assertBadRequest();
        }
        $this->putJson($url, $input + ['company_id' => $other->company_id], $match)
            ->assertUnprocessable()->assertJsonValidationErrors('company_id');
        $invalid = $input;
        $invalid['settings']['sections'][0]['id'] = 'report_identity';
        $this->putJson($url, $invalid, $match)->assertUnprocessable()->assertJsonValidationErrors('settings.sections.0.id');
        $this->getJson(str_replace('daily_site_report', 'invoice', $url))
            ->assertUnprocessable()->assertJsonValidationErrors('document_type');
        $this->deleteJson($url, [], $match)->assertOk()->assertJsonPath('data.revision', 0);
        $this->assertDatabaseCount('company_document_settings', 0);

        $this->putJson($url, $input, $match)->assertOk()->assertHeader('ETag', '"1"')
            ->assertJsonPath('data.settings.branding.primary_color', '#AABBCC');
        $this->getJson($url)->assertOk()->assertJsonPath('data.settings.branding.primary_color', '#AABBCC');
        $this->putJson($url, $input, $match)->assertStatus(412);
        $this->deleteJson($url, [], $match)->assertStatus(412);
        $this->putJson($url, $input, ['If-Match' => '"1"'])->assertOk()->assertJsonPath('data.revision', 1);
        $this->actingAs($other)->getJson($url)->assertOk()->assertJsonPath('data.revision', 0);

        $this->actingAs($owner)->deleteJson($url, [], ['If-Match' => '"1"'])->assertOk()
            ->assertHeader('ETag', '"2"')->assertJsonPath('data.settings', $defaults['defaults']);
        $this->assertDatabaseCount('company_document_settings', 1);
        $events = DB::table('activity_log')->whereIn('event', ['company.document_settings_saved', 'company.document_settings_reset'])
            ->orderBy('id')->get();
        $this->assertSame(['company.document_settings_saved', 'company.document_settings_reset'], $events->pluck('event')->all());
        foreach ($events as $revision => $event) {
            $this->assertSame($owner->id, (int) $event->causer_id);
            $this->assertSame([
                'company_id' => $company->id, 'document_type' => 'daily_site_report', 'template_id' => $input['template_id'],
                'previous_revision' => $revision, 'new_revision' => $revision + 1, 'changed_keys' => ['branding.primary_color'],
            ], json_decode($event->properties, true));
        }

        DB::unprepared("CREATE TEMP TRIGGER reject_settings_audit BEFORE INSERT ON activity_log
            WHEN NEW.event = 'company.document_settings_saved'
            BEGIN SELECT RAISE(ABORT, 'Synthetic audit failure'); END");
        try {
            $this->putJson($url, $input, ['If-Match' => '"2"'])->assertInternalServerError();
            $this->getJson($url)->assertOk()->assertJsonPath('data.revision', 2)
                ->assertJsonPath('data.settings', $defaults['defaults']);
        } finally {
            DB::unprepared('DROP TRIGGER reject_settings_audit');
        }

        $this->grantRole($owner, 'client');
        $owner->unsetRelation('roles')->unsetRelation('permissions');
        $this->getJson($url)->assertForbidden();
        $this->putJson($url, $input)->assertForbidden();
        $this->deleteJson($url)->assertForbidden();
        $staff = User::factory()->for($company)->create(['status' => User::STATUS_ACTIVE]);
        $this->actingAs($staff)->getJson($url)->assertForbidden();
    }

    public function test_document_settings_migration_rolls_back_without_changing_existing_companies(): void
    {
        $company = Company::factory()->create();
        $before = $company->refresh()->getRawOriginal();
        $migration = require database_path('migrations/2026_12_29_090000_create_company_document_settings_table.php');
        try {
            $migration->down();
            $this->assertFalse(Schema::hasTable('company_document_settings'));
        } finally {
            $migration->up();
        }

        $this->assertSame($before, $company->refresh()->getRawOriginal());
        $this->assertTrue(Schema::hasColumns('company_document_settings', ['id', 'company_id', 'document_type', 'template_id', 'schema_version', 'overrides', 'revision', 'created_at', 'updated_at']));
        $this->assertTrue(Schema::hasIndex('company_document_settings', ['company_id', 'document_type'], 'unique'));
        $this->assertDatabaseCount('company_document_settings', 0);
    }

    public function test_document_settings_are_scoped_revisioned_and_audited_without_resetting_revision_history(): void
    {
        $company = Company::factory()->create();
        $other = Company::factory()->create();
        $actor = User::factory()->for($company)->create(['status' => User::STATUS_ACTIVE]);
        $otherActor = User::factory()->for($other)->create(['status' => User::STATUS_ACTIVE]);
        $this->grantRole($actor, 'company_admin');
        $this->grantRole($otherActor, 'company_admin');
        $service = app(CompanyDocumentSettingsService::class);
        $type = 'daily_site_report';
        $template = 'daily_site_report_premium';

        $this->asDocumentSettingsCompany($company, function () use ($actor, $service, $type, $template): void {
            $default = $service->resolve($actor, $type);
            $this->assertSame(0, $default['revision']);
            $this->assertTrue($default['using_defaults']);
            $this->assertSame($default, $service->reset($actor, $type, 0));
            $this->assertDatabaseCount('company_document_settings', 0);
            $settings = $default['settings'];
            $settings['branding']['primary_color'] = '#aa00bc';
            $settings['sections'] = array_reverse($settings['sections']);
            $settings['sections'][0]['visible'] = false;

            $saved = $service->save($actor, $type, $template, 1, $settings, 0);
            $this->assertSame(1, $saved['revision']);
            $this->assertSame('#AA00BC', $saved['settings']['branding']['primary_color']);
            $this->assertSame($settings['sections'], $saved['settings']['sections']);
            $this->assertSame($saved, $service->save($actor, $type, $template, 1, $settings, 1));
            $this->assertSame($saved, $service->resolve($actor, $type));
            $this->assertSame(['branding', 'sections'], array_keys(CompanyDocumentSetting::query()->firstOrFail()->overrides));
            $this->assertSame(1, $actor->company->documentSettings()->count());
            $this->assertDatabaseHas('activity_log', ['event' => 'company.document_settings_saved', 'causer_id' => $actor->id]);
            $audit = DB::table('activity_log')->where('event', 'company.document_settings_saved')->first();
            $this->assertSame(['branding.primary_color', 'sections'], json_decode($audit->properties, true)['changed_keys']);
        });

        $this->asDocumentSettingsCompany($other, function () use ($service, $actor, $otherActor, $type, $template): void {
            $this->assertThrows(fn () => $service->resolve($actor, $type), AuthorizationException::class);
            $default = $service->resolve($otherActor, $type);
            $this->assertSame(0, $default['revision']);
            $this->assertSame(0, CompanyDocumentSetting::query()->count());
            $settings = $default['settings'];
            $settings['photographs']['columns'] = 1;
            $this->assertSame(1, $service->save($otherActor, $type, $template, 1, $settings, 0)['revision']);
        });

        $this->asDocumentSettingsCompany($company, function () use ($actor, $service, $type, $template): void {
            $before = $service->resolve($actor, $type);
            $this->assertSame('#AA00BC', $before['settings']['branding']['primary_color']);
            $this->assertSame(2, $before['settings']['photographs']['columns']);
            $invalid = $before['settings'];
            $invalid['photographs']['columns'] = 3;
            $this->assertThrows(fn () => $service->save($actor, $type, $template, 1, $invalid, 1), ValidationException::class);
            $this->assertSame($before, $service->resolve($actor, $type));

            $reset = $service->reset($actor, $type, 1);
            $this->assertTrue($reset['using_defaults']);
            $this->assertSame(2, $reset['revision']);
            $this->assertSame($reset, $service->reset($actor, $type, 2));
            $this->assertDatabaseHas('activity_log', ['event' => 'company.document_settings_reset', 'causer_id' => $actor->id]);
            try {
                $service->save($actor, $type, $template, 1, $before['settings'], 1);
                $this->fail('A revision from before reset must not be accepted.');
            } catch (HttpException $exception) {
                $this->assertSame(412, $exception->getStatusCode());
            }
            $this->assertSame($reset, $service->resolve($actor, $type));
        });
    }

    public function test_document_settings_reject_unknown_and_unapproved_configuration(): void
    {
        $registry = app(DocumentTemplateRegistry::class);
        $type = 'daily_site_report';
        $template = 'daily_site_report_premium';
        $definition = $registry->definition($type);
        $defaults = $definition['defaults'];
        $this->assertSame(['report_identity', 'project_information', 'work_summary'], $definition['mandatory_sections']);
        $this->assertSame($defaults, $registry->normalize($type, $template, 1, $defaults));
        $this->assertThrows(fn () => $registry->definition('invoice'), ValidationException::class);
        $this->assertThrows(fn () => $registry->normalize($type, 'unsupported', 1, $defaults), ValidationException::class);
        $this->assertThrows(fn () => $registry->normalize($type, $template, '1', $defaults), ValidationException::class);
        foreach ([
            'header.style' => 'display:none',
            'branding.primary_color' => '#abc',
            'header.heading' => str_repeat('A', 81),
            'header.subtitle' => str_repeat('A', 121),
            'footer.text' => str_repeat('A', 161),
            'header.show_company_information' => 'true',
            'header.show_logo' => 'true',
            'header.report_date' => 'custom',
            'footer.page_numbering' => 'custom',
            'formatting.typography' => 'custom',
            'photographs.columns' => '2',
            'sections.0.id' => 'work_summary',
            'sections.0.visible' => 0,
            'sections.1.id' => 'site_conditions',
            'header.unapproved_markup' => '<script>',
        ] as $field => $value) {
            $settings = $defaults;
            data_set($settings, $field, $value);
            $this->assertThrows(fn () => $registry->normalize($type, $template, 1, $settings), ValidationException::class);
        }
        $settings = $defaults;
        $settings['header']['heading'] = '<script>';
        $this->assertThrows(fn () => $registry->normalize($type, $template, 1, $settings), ValidationException::class);
    }

    public function test_document_settings_fail_closed_to_defaults_for_invalid_storage_and_deny_unauthorized_actors(): void
    {
        $company = Company::factory()->create();
        $owner = User::factory()->for($company)->create(['status' => User::STATUS_ACTIVE]);
        $mixed = User::factory()->for($company)->create(['status' => User::STATUS_ACTIVE]);
        $staff = User::factory()->for($company)->create(['status' => User::STATUS_ACTIVE]);
        $ownerRole = $this->grantRole($owner, 'company_admin');
        $this->grantRole($mixed, 'company_admin');
        $this->grantRole($mixed, 'client');
        $this->grantRole($staff, 'site_supervisor');
        $service = app(CompanyDocumentSettingsService::class);

        $this->asDocumentSettingsCompany($company, function () use ($company, $owner, $ownerRole, $mixed, $staff, $service): void {
            $type = 'daily_site_report';
            $this->assertThrows(fn () => $service->resolve($mixed, $type), AuthorizationException::class);
            $this->assertThrows(fn () => $service->reset($mixed, $type, 0), AuthorizationException::class);
            $this->assertThrows(fn () => $service->resolve($staff, $type), AuthorizationException::class);
            DB::table('company_document_settings')->insert([
                'company_id' => $company->id, 'document_type' => $type, 'template_id' => 'daily_site_report_premium',
                'schema_version' => 1, 'revision' => 5, 'overrides' => '{"header":{"unknown_key":true}}',
            ]);
            $settings = $service->resolve($owner, $type);
            $this->assertFalse($settings['stored_settings_valid']);
            $this->assertTrue($settings['using_defaults']);
            $this->assertSame(5, $settings['revision']);
            $this->assertSame(['header' => ['unknown_key' => true]], CompanyDocumentSetting::query()->firstOrFail()->overrides);
            $this->assertSame(6, $service->reset($owner, $type, 5)['revision']);
            $ownerRole->revokePermissionTo('company.update');
            $owner->unsetRelation('roles')->unsetRelation('permissions');
            $this->assertSame(6, $service->resolve($owner, $type)['revision']);
            $this->assertThrows(fn () => $service->reset($owner, $type, 6), AuthorizationException::class);
        });
        $this->assertThrows(fn () => $service->resolve($owner, 'daily_site_report'), AuthorizationException::class);
    }

    private function asDocumentSettingsCompany(Company $company, \Closure $callback): void
    {
        setPermissionsTeamId($company->id);
        try {
            $this->withinCompany($company, $callback);
        } finally {
            setPermissionsTeamId(null);
        }
    }

    public function test_companies_table_has_the_required_schema(): void
    {
        $this->assertTrue(Schema::hasTable('companies'));
        $this->assertTrue(Schema::hasColumns('companies', [
            'id',
            'name',
            'slug',
            'logo',
            'email',
            'phone',
            'address',
            'city',
            'country',
            'currency',
            'timezone',
            'subscription_plan_id',
            'subscription_status',
            'trial_ends_at',
            'status',
            'created_at',
            'updated_at',
            'deleted_at',
        ]));
        $this->assertTrue(Schema::hasColumn('users', 'company_id'));
        $this->assertTrue(Schema::hasIndex('users', ['company_id']));
    }

    public function test_company_can_be_created_and_slug_must_be_unique(): void
    {
        Company::create([
            'name' => 'North Star Construction',
            'slug' => 'north-star-construction',
        ]);

        $this->assertDatabaseHas('companies', [
            'slug' => 'north-star-construction',
            'currency' => 'PKR',
            'timezone' => 'Asia/Karachi',
            'subscription_status' => 'trial',
            'status' => 'active',
        ]);

        $this->expectException(QueryException::class);

        Company::create([
            'name' => 'Duplicate Slug Company',
            'slug' => 'north-star-construction',
        ]);
    }

    public function test_company_has_many_users_and_user_belongs_to_company(): void
    {
        $company = Company::factory()->create();
        $user = User::factory()->for($company)->create();

        $this->assertTrue($company->users->contains($user));
        $this->assertTrue($user->company->is($company));
    }

    public function test_users_can_remain_valid_without_a_company(): void
    {
        $user = User::factory()->create();

        $this->assertNull($user->company_id);
        $this->assertNull($user->company);
    }

    public function test_soft_deleting_a_company_does_not_delete_its_users(): void
    {
        $company = Company::factory()->create();
        $user = User::factory()->for($company)->create();

        $company->delete();

        $this->assertSoftDeleted($company);
        $this->assertDatabaseHas('users', ['id' => $user->id]);
    }

    public function test_database_restricts_hard_deletion_while_users_are_assigned(): void
    {
        $company = Company::factory()->create();
        $user = User::factory()->for($company)->create();

        try {
            $company->forceDelete();
            $this->fail('Expected the company foreign key to restrict deletion.');
        } catch (QueryException) {
            $this->assertDatabaseHas('companies', ['id' => $company->id]);
            $this->assertDatabaseHas('users', ['id' => $user->id]);
        }
    }

    public function test_company_factory_supports_active_suspended_and_trial_states(): void
    {
        $active = Company::factory()->active()->create();
        $suspended = Company::factory()->suspended()->create();
        $trial = Company::factory()->trial()->create();

        $this->assertSame(Company::STATUS_ACTIVE, $active->status);
        $this->assertSame(Company::STATUS_SUSPENDED, $suspended->status);
        $this->assertSame(Company::SUBSCRIPTION_STATUS_TRIAL, $trial->subscription_status);
        $this->assertNotNull($trial->trial_ends_at);
        $this->assertNotSame($active->slug, $suspended->slug);
    }

    public function test_existing_user_creation_api_cannot_inject_company_id(): void
    {
        $adminCompany = Company::factory()->create();
        $admin = User::factory()->for($adminCompany)->create(['role' => 'admin']);
        $this->grantRole($admin, 'company_admin');
        $otherCompany = Company::factory()->create();
        $token = $admin->createToken('test')->plainTextToken;

        $response = $this->withToken($token)->postJson('/api/v1/users', [
            'first_name' => 'Ayesha',
            'last_name' => 'Khan',
            'email' => 'ayesha@example.com',
            'phone' => '03001234567',
            'password' => 'secure-password',
            'role' => 'supervisor',
            'department' => 'Site Operations',
            'company_id' => $otherCompany->id,
        ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['company_id']);

        $this->assertDatabaseMissing('users', [
            'email' => 'ayesha@example.com',
        ]);
    }

    public function test_company_assignment_command_is_explicit_and_idempotent(): void
    {
        $company = Company::factory()->create();
        $user = User::factory()->create();

        $this->artisan('company:assign-users', [
            'company' => $company->id,
            'user_ids' => [$user->id],
        ])->assertSuccessful();
        $this->assertNull($user->fresh()->company_id);

        $this->artisan('company:assign-users', [
            'company' => $company->id,
            'user_ids' => [$user->id],
            '--commit' => true,
        ])->assertSuccessful();
        $this->assertSame($company->id, $user->fresh()->company_id);

        $this->artisan('company:assign-users', [
            'company' => $company->id,
            'user_ids' => [$user->id],
            '--commit' => true,
        ])->assertSuccessful();
        $this->assertSame($company->id, $user->fresh()->company_id);
    }
}
