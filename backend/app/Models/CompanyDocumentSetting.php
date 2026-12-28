<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use LogicException;

class CompanyDocumentSetting extends Model
{
    use BelongsToCompany;

    protected $guarded = ['*'];

    protected $attributes = ['schema_version' => 1, 'revision' => 1];

    protected static function booted(): void
    {
        static::saving(function (self $setting): void {
            if ($setting->revision < 1) {
                throw new LogicException('Document settings revision must be positive.');
            }

            if ($setting->exists && $setting->isDirty('document_type')) {
                throw new LogicException('Document type cannot be changed.');
            }
        });
    }

    protected function casts(): array
    {
        return [
            'overrides' => 'array',
            'schema_version' => 'integer',
            'revision' => 'integer',
        ];
    }
}
