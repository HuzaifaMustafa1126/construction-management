<?php

namespace App\Http\Requests\Api\V1;

use App\Http\Requests\Api\V1\Concerns\DailySiteReportRules;
use Illuminate\Foundation\Http\FormRequest;

class UpdateDailySiteReportRequest extends FormRequest
{
    use DailySiteReportRules;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return array_merge($this->contentRules(true), $this->protectedRules());
    }
}
