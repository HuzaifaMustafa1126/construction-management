<?php

namespace App\Services;

use App\Models\Company;
use App\Models\CompanyDocumentSetting;
use App\Models\User;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class CompanyDocumentSettingsService
{
    public function __construct(
        private readonly TenantContext $tenant,
        private readonly DocumentTemplateRegistry $registry,
    ) {}

    public function resolve(User $actor, string $documentType): array
    {
        Gate::forUser($actor)->authorize('viewAny', CompanyDocumentSetting::class);
        $definition = $this->registry->definition($documentType);

        return DB::transaction(function () use ($documentType, $definition): array {
            $this->requireTable();

            return $this->read($documentType, $definition);
        });
    }

    /** Call only after authorizing the report recipient, inside the PDF snapshot transaction. */
    public function forAuthorizedReport(int $companyId, bool $client): array
    {
        abort_unless($this->tenant->hasCompany() && $companyId === $this->tenant->companyId(), 403);
        $type = 'daily_site_report';
        $definition = $this->registry->definition($type);

        if (! Schema::hasTable('company_document_settings')) {
            // Retain the pre-migration section sequence, using only server-owned defaults.
            return $this->effective($type, $definition, null) + [
                'section_layout' => DailySiteReportPdfData::DEFAULT_SECTION_LAYOUT,
            ];
        }

        $presentation = $this->read($type, $definition);

        return $this->project($presentation, $client);
    }

    public function preview(User $actor, array $input): array
    {
        $type = 'daily_site_report';
        $presentation = $this->resolve($actor, $type);
        $candidate = $this->registry->normalize($type, $input['template_id'], $input['schema_version'], $input['settings']);
        if ($candidate !== $presentation['settings']) {
            Gate::forUser($actor)->authorize('manage', CompanyDocumentSetting::class);
        }
        $presentation['settings'] = $candidate;

        return $this->project($presentation, $input['audience'] === 'client');
    }

    private function project(array $presentation, bool $client): array
    {
        if ($client) {
            $definition = $this->registry->definition($presentation['document_type']);
            foreach (['header' => ['heading', 'subtitle'], 'footer' => ['text', 'show_company_contacts']] as $group => $fields) {
                foreach ($fields as $field) {
                    $presentation['settings'][$group][$field] = $definition['defaults'][$group][$field];
                }
            }
        }

        return $presentation;
    }

    private function requireTable(): void
    {
        abort_unless(Schema::hasTable('company_document_settings'), 503, 'Company document settings require the database migration.');
    }

    private function read(string $documentType, array $definition): array
    {
        $record = CompanyDocumentSetting::query()->useWritePdo()->where('document_type', $documentType)->first();

        return $this->effective($documentType, $definition, $record);
    }

    public function save(User $actor, string $documentType, string $templateId, mixed $schemaVersion, array $settings, int $expectedRevision): array
    {
        Gate::forUser($actor)->authorize('manage', CompanyDocumentSetting::class);
        $definition = $this->registry->definition($documentType);
        $normalized = $this->registry->normalize($documentType, $templateId, $schemaVersion, $settings);

        return $this->persist($actor, $documentType, $definition, $normalized, $expectedRevision, 'saved');
    }

    public function reset(User $actor, string $documentType, int $expectedRevision): array
    {
        Gate::forUser($actor)->authorize('manage', CompanyDocumentSetting::class);
        $definition = $this->registry->definition($documentType);

        return $this->persist($actor, $documentType, $definition, $definition['defaults'], $expectedRevision, 'reset');
    }

    private function effective(string $documentType, array $definition, ?CompanyDocumentSetting $record): array
    {
        $settings = $definition['defaults'];
        $valid = true;

        if ($record) {
            try {
                $overrides = $record->overrides;
                $raw = $record->getRawOriginal('overrides');
                if ($raw !== null && (! is_array($overrides) || ! json_decode($raw) instanceof \stdClass)) {
                    throw ValidationException::withMessages(['settings' => 'Stored overrides must be an object.']);
                }
                $merged = $settings;
                foreach ($overrides ?? [] as $group => $values) {
                    $merged[$group] = $group !== 'sections' && is_array($settings[$group] ?? null) && is_array($values)
                        ? array_replace($settings[$group], $values)
                        : $values;
                }
                $settings = $this->registry->normalize($documentType, $record->template_id, $record->schema_version, $merged);
            } catch (ValidationException) {
                // Fail closed to the complete trusted defaults without repairing the row on read.
                $valid = false;
            }
        }

        return [
            'document_type' => $documentType,
            'template_id' => $definition['template_id'],
            'schema_version' => $definition['schema_version'],
            'revision' => $record?->revision ?? 0,
            'using_defaults' => $settings === $definition['defaults'],
            'stored_settings_valid' => $valid,
            'settings' => $settings,
        ];
    }

    private function persist(User $actor, string $documentType, array $definition, array $settings, int $expectedRevision, string $event): array
    {
        return DB::transaction(function () use ($actor, $documentType, $definition, $settings, $expectedRevision, $event): array {
            $this->requireTable();

            // The tenant parent exists even before the first settings row and serializes its creation.
            $company = Company::query()->whereKey($this->tenant->companyId())
                ->where('status', Company::STATUS_ACTIVE)->lockForUpdate()->first();
            abort_unless($company, 403, 'Company access is unavailable.');

            $record = CompanyDocumentSetting::query()->where('document_type', $documentType)->lockForUpdate()->first();
            $before = $this->effective($documentType, $definition, $record);
            abort_unless($before['revision'] === $expectedRevision, 412, 'Document settings were changed. Reload and retry.');

            if ($before['stored_settings_valid'] && $before['settings'] === $settings
                && ($event !== 'reset' || $record?->overrides === null)) {
                return $before;
            }

            $overrides = array_filter($settings, fn (array $group, string $key) => $group !== $definition['defaults'][$key], ARRAY_FILTER_USE_BOTH);
            $record ??= new CompanyDocumentSetting;
            $record->forceFill([
                'document_type' => $documentType,
                'template_id' => $definition['template_id'],
                'schema_version' => $definition['schema_version'],
                'overrides' => $overrides ?: null,
                'revision' => $before['revision'] + 1,
            ])->save();

            activity('company')->causedBy($actor)->performedOn($record)->event("company.document_settings_{$event}")
                ->withProperties([
                    'company_id' => $company->id,
                    'document_type' => $documentType,
                    'template_id' => $definition['template_id'],
                    'previous_revision' => $before['revision'],
                    'new_revision' => $record->revision,
                    'changed_keys' => $this->changedKeys($before['settings'], $settings),
                ])->log("company.document_settings_{$event}");

            return $this->effective($documentType, $definition, $record->refresh());
        }, 3);
    }

    private function changedKeys(array $before, array $settings): array
    {
        $keys = [];
        foreach ($settings as $group => $values) {
            if ($group === 'sections') {
                if ($values !== $before[$group]) {
                    $keys[] = $group;
                }

                continue;
            }
            foreach ($values as $field => $value) {
                if ($value !== $before[$group][$field]) {
                    $keys[] = "{$group}.{$field}";
                }
            }
        }

        return $keys;
    }
}
