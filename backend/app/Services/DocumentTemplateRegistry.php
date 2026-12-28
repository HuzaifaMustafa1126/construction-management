<?php

namespace App\Services;

use Closure;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class DocumentTemplateRegistry
{
    public function definition(string $documentType): array
    {
        $templates = config('document_templates');
        if (! isset($templates[$documentType])) {
            throw ValidationException::withMessages(['document_type' => 'The document type is not supported.']);
        }

        $definition = $templates[$documentType];
        $definition['defaults']['sections'] = array_map(
            fn (string $id) => ['id' => $id, 'visible' => true],
            $definition['section_order'],
        );

        return $definition;
    }

    public function normalize(string $documentType, string $templateId, mixed $schemaVersion, array $settings): array
    {
        $definition = $this->definition($documentType);
        Validator::make([
            'template_id' => $templateId, 'schema_version' => $schemaVersion, 'settings' => $settings,
        ], $this->rules($definition))->validate();

        foreach (['primary_color', 'accent_color'] as $field) {
            $settings['branding'][$field] = strtoupper($settings['branding'][$field]);
        }
        foreach (['header.heading', 'header.subtitle', 'footer.text'] as $field) {
            [$group, $key] = explode('.', $field);
            if ($settings[$group][$key] !== null) {
                $settings[$group][$key] = trim($settings[$group][$key]);
            }
        }

        // Canonical key order keeps revisions independent of JSON object key order.
        $ordered = [];
        foreach ($definition['defaults'] as $group => $defaults) {
            $ordered[$group] = $group === 'sections'
                ? array_map(fn (array $section) => ['id' => $section['id'], 'visible' => $section['visible']], $settings[$group])
                : array_replace($defaults, $settings[$group]);
        }

        return $ordered;
    }

    private function rules(array $definition): array
    {
        $boolean = $this->oneOf([true, false]);
        $color = ['required', 'string', 'regex:/\A#[0-9a-fA-F]{6}\z/'];
        $rules = [
            'template_id' => ['required', $this->oneOf([$definition['template_id']])],
            'schema_version' => ['required', $this->oneOf([$definition['schema_version']])],
            'settings' => ['required', 'array:'.implode(',', array_keys($definition['defaults']))],
            'settings.branding.primary_color' => $color,
            'settings.branding.accent_color' => $color,
            'settings.header.heading' => ['required', 'string', 'max:80', $this->plainText()],
            'settings.header.subtitle' => ['present', 'nullable', 'string', 'max:120', $this->plainText()],
            'settings.header.show_company_information' => ['required', $boolean],
            'settings.footer.text' => ['present', 'nullable', 'string', 'max:160', $this->plainText()],
            'settings.footer.show_company_contacts' => ['required', $boolean],
            'settings.sections' => ['required', 'array', 'list', 'size:'.count($definition['section_order'])],
            'settings.sections.*' => ['required', 'array:id,visible'],
            'settings.sections.*.id' => ['required', 'distinct:strict', $this->oneOf($definition['section_order'])],
            'settings.sections.*.visible' => ['required', $boolean],
            'settings.photographs.show_captions' => ['required', $boolean],
        ];
        foreach ($definition['defaults'] as $group => $defaults) {
            if ($group !== 'sections') {
                $rules["settings.{$group}"] = ['required', 'array:'.implode(',', array_keys($defaults))];
            }
        }
        foreach ($definition['options'] as $field => $options) {
            $rules["settings.{$field}"] = ['required', $this->oneOf($options)];
        }

        return $rules;
    }

    private function oneOf(array $options): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail) use ($options): void {
            if (! in_array($value, $options, true)) {
                $fail('The :attribute value is not supported.');
            }
        };
    }

    private function plainText(): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail): void {
            if (is_string($value) && preg_match('~[<>\x00-\x1f\x7f]|(?:https?|file|javascript|data):|(?:^|\s)(?:[a-z]:[\\\\/]|[\\\\/]{2})~i', $value)) {
                $fail('The :attribute must contain plain text without links or paths.');
            }
        };
    }
}
