<?php

namespace App\Http\Requests\Api\V1;

use App\Models\CompanyDocumentSetting;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Validator;

class WriteCompanyDocumentSettingsRequest extends FormRequest
{
    private int $expectedRevision;

    public function authorize(): bool
    {
        Gate::authorize('manage', CompanyDocumentSetting::class);

        $headers = $this->headers->all('if-match');
        abort_if($headers === [], 428, 'An If-Match revision is required.');
        $header = $headers[0];
        abort_unless(count($headers) === 1 && preg_match('/\A"(0|[1-9][0-9]*)"\z/', $header, $matches)
            && filter_var($matches[1], FILTER_VALIDATE_INT) !== false, 400, 'If-Match must contain one quoted non-negative integer.');
        $this->expectedRevision = (int) $matches[1];

        return true;
    }

    public function expectedRevision(): int
    {
        return $this->expectedRevision;
    }

    public function rules(): array
    {
        return $this->isMethod('PUT') ? [
            'template_id' => ['required', 'string'],
            'schema_version' => ['required', 'integer'],
            'settings' => ['required', 'array'],
        ] : [];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            foreach (array_diff(array_keys($this->all()), array_keys($this->rules())) as $field) {
                $validator->errors()->add($field, 'This field is not supported.');
            }
        }];
    }
}
