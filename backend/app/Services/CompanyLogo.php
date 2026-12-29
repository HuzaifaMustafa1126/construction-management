<?php

namespace App\Services;

use App\Models\Company;
use App\Models\CompanyDocumentSetting;
use App\Models\User;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

final class CompanyLogo
{
    private const EDGE = 512;

    private const MAX_BYTES = 2 * 1024 * 1024;

    public function __construct(
        private readonly SitePhotoImageProcessor $processor,
        private readonly TenantContext $tenant,
    ) {}

    public static function reserved(?string $value): bool
    {
        return str_starts_with((string) $value, 'brand:v1:');
    }

    private static function reference(int $companyId, string $id, string $digest, ?string $key = null): string
    {
        $signature = hash_hmac('sha256', "company-logo-v1:{$companyId}:{$id}:{$digest}", $key ?? config('app.key'));

        return "brand:v1:{$id}:{$digest}:{$signature}";
    }

    private static function identity(int $companyId, ?string $reference): ?array
    {
        if (! preg_match('/\Abrand:v1:([a-f0-9]{32}):([a-f0-9]{64}):[a-f0-9]{64}\z/', (string) $reference, $match)) {
            return null;
        }

        foreach ([config('app.key'), ...config('app.previous_keys', [])] as $key) {
            if ($key && hash_equals(self::reference($companyId, $match[1], $match[2], $key), $reference)) {
                return ['id' => $match[1], 'digest' => $match[2]];
            }
        }

        return null;
    }

    private static function directory(int $companyId): string
    {
        return "companies/{$companyId}/branding/logos";
    }

    private function normalize(UploadedFile $upload): array
    {
        $invalid = static fn () => ValidationException::withMessages(['logo' => 'Use a readable static PNG, JPEG or WebP up to 2 MiB and 2048 by 2048 pixels.']);
        try {
            $source = $this->processor->source($upload->getPathname(), self::MAX_BYTES, 2048, 4194304)['image'];
        } catch (RuntimeException $exception) {
            abort_if(in_array($exception->getMessage(), ['gd_unavailable', 'codec_unavailable'], true), 503, 'Image processing unavailable.');
            throw $invalid();
        }
        $sourceWidth = imagesx($source);
        $sourceHeight = imagesy($source);
        $scale = min(1, self::EDGE / max($sourceWidth, $sourceHeight));
        $width = max(1, (int) round($sourceWidth * $scale));
        $height = max(1, (int) round($sourceHeight * $scale));
        $image = imagecreatetruecolor($width, $height);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        if (! imagecopyresampled($image, $source, 0, 0, 0, 0, $width, $height, $sourceWidth, $sourceHeight)) {
            throw $invalid();
        }
        ob_start();
        try {
            $ok = @imagepng($image, null, 6);
            $png = ob_get_contents();
        } finally {
            ob_end_clean();
        }
        if (! $ok || ! $png || strlen($png) > self::MAX_BYTES || ! @imagecreatefromstring($png)) {
            throw $invalid();
        }

        return compact('png', 'width', 'height');
    }

    /** Read only the writer's current tenant-bound reference. Never interpret a legacy value. */
    public function current(): ?array
    {
        $companyId = $this->tenant->companyId();
        $reference = Company::query()->useWritePdo()->whereKey($companyId)->value('logo');
        $asset = self::identity($companyId, $reference);
        if (! $asset) {
            return null;
        }
        $path = SitePhotoDerivativeFiles::privatePath(self::directory($companyId).'/'.$asset['id'].'.png');
        if (! $path || ! is_file($path) || ! is_readable($path)) {
            return null;
        }
        $png = @file_get_contents($path, length: self::MAX_BYTES + 1);
        if (! $png || strlen($png) > self::MAX_BYTES || ! hash_equals($asset['digest'], hash('sha256', $png))) {
            return null;
        }
        $info = @getimagesizefromstring($png);
        if (! $info || $info[2] !== IMAGETYPE_PNG || min($info[0], $info[1]) < 1 || max($info[0], $info[1]) > self::EDGE) {
            return null;
        }

        return ['id' => $asset['id'], 'width' => $info[0], 'height' => $info[1], 'png' => $png];
    }

    public function change(User $actor, ?UploadedFile $upload): ?array
    {
        Gate::forUser($actor)->authorize('manage', CompanyDocumentSetting::class);
        $companyId = $this->tenant->companyId();
        $new = $upload ? $this->normalize($upload) : null;
        $candidate = null;
        try {
            return DB::transaction(function () use ($actor, $companyId, $new, &$candidate): ?array {
                $company = Company::query()->whereKey($companyId)->where('status', Company::STATUS_ACTIVE)->lockForUpdate()->first();
                abort_unless($company, 403);
                $old = self::identity($companyId, $company->logo);
                if (! $new && ! $old) {
                    return null;
                }

                $company->logo = null;
                if ($new) {
                    $id = bin2hex(random_bytes(16));
                    $digest = hash('sha256', $new['png']);
                    $this->writePrivateFile($companyId, $id, $digest, $new['png'], $candidate);
                    $company->logo = self::reference($companyId, $id, $digest);
                }

                abort_unless($company->save(), 503, 'Logo change failed.');
                $event = ! $new ? 'company.logo_removed' : ($old ? 'company.logo_replaced' : 'company.logo_uploaded');
                activity('company')->causedBy($actor)->performedOn($company)->event($event)
                    ->withProperties(['company_id' => $companyId, 'previous_asset_id' => $old['id'] ?? null,
                        'asset_id' => $candidate, 'width' => $new['width'] ?? null, 'height' => $new['height'] ?? null])->log($event);
                if ($old) {
                    DB::afterCommit(fn () => $this->discardIfUnused($companyId, $old['id']));
                }

                return $new ? ['id' => $candidate, 'width' => $new['width'], 'height' => $new['height'], 'mime_type' => 'image/png'] : null;
            });
        } catch (Throwable $exception) {
            if ($candidate) {
                $this->discardIfUnused($companyId, $candidate);
            }
            throw $exception;
        }
    }

    private function writePrivateFile(int $companyId, string $id, string $digest, string $png, ?string &$owned): void
    {
        $folder = self::directory($companyId);
        $relative = '';
        $root = Storage::disk('local')->path('');
        abort_unless(is_dir($root) || @mkdir($root, 0700, true) || is_dir($root), 503, 'Logo storage unavailable.');
        foreach (explode('/', $folder) as $part) {
            $relative = ltrim($relative.'/'.$part, '/');
            $path = Storage::disk('local')->path($relative);
            abort_unless(is_dir($path) || @mkdir($path, 0700) || is_dir($path), 503, 'Logo storage unavailable.');
            $path = SitePhotoDerivativeFiles::privatePath($relative);
            abort_unless($path, 503, 'Logo storage unavailable.');
        }
        $file = $path.DIRECTORY_SEPARATOR.$id.'.png';
        $handle = @fopen($file, 'xb');
        abort_unless($handle, 503, 'Logo storage unavailable.');
        $owned = $id;
        try {
            abort_unless(fwrite($handle, $png) === strlen($png) && fflush($handle), 503, 'Logo storage unavailable.');
        } finally {
            fclose($handle);
        }
        abort_unless(SitePhotoDerivativeFiles::privatePath($folder.'/'.$id.'.png') === $file
            && @hash_file('sha256', $file) === $digest, 503, 'Logo storage unavailable.');
    }

    private function discardIfUnused(int $companyId, string $id): void
    {
        try {
            $company = Company::withTrashed()->useWritePdo()->find($companyId);
            if (! $company || str_contains((string) $company->logo, ':'.$id.':')) {
                return;
            }
            // Asset IDs are single-use. A retired ID can never be assigned again.
            $file = SitePhotoDerivativeFiles::privatePath(self::directory($companyId).'/'.$id.'.png');
            if ($file && is_file($file) && ! @unlink($file)) {
                logger()->warning('Company logo cleanup failed.', ['company_id' => $companyId, 'asset_id' => $id]);
            }
        } catch (Throwable $error) {
            report($error);
        }
    }
}
