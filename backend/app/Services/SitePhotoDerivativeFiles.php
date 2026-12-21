<?php

namespace App\Services;

use App\Models\SitePhoto;
use App\Models\SitePhotoDerivative;
use Illuminate\Support\Facades\Storage;

class SitePhotoDerivativeFiles
{
    public const EDGES = [
        SitePhotoDerivative::VARIANT_THUMBNAIL => 400,
        SitePhotoDerivative::VARIANT_PREVIEW => 1600,
    ];

    public static function originalPath(SitePhoto $photo): ?string
    {
        $prefix = "companies/{$photo->company_id}/projects/{$photo->project_id}/site-photos/";

        return $photo->storage_disk === 'local' && preg_match('/\A[a-zA-Z0-9_-]+\.(?:jpg|png|webp)\z/', $photo->stored_filename)
            && $photo->storage_path === $prefix.$photo->stored_filename ? $photo->storage_path : null;
    }

    public static function directory(SitePhoto $photo, int $version): string
    {
        return "companies/{$photo->company_id}/projects/{$photo->project_id}/site-photos/derivatives/{$photo->id}/{$version}";
    }

    public static function privatePath(string $relative): ?string
    {
        // Resolve every component, including Windows junctions, and discard cached
        // paths before checking a source that may have changed since selection.
        clearstatcache(true);
        $disk = Storage::disk('local');
        $root = realpath($disk->path(''));
        if ($root === false || str_contains($relative, '\\') || str_contains($relative, ':')) {
            return null;
        }
        $expected = rtrim($root, '/\\');
        foreach (explode('/', $relative) as $component) {
            if (in_array($component, ['', '.', '..'], true)) {
                return null;
            }
            $expected .= DIRECTORY_SEPARATOR.$component;
            if (is_link($expected) || realpath($expected) !== $expected) {
                return null;
            }
        }

        return $expected;
    }

    public static function ready(SitePhoto $photo, SitePhotoDerivative $derivative): bool
    {
        $edge = self::EDGES[$derivative->variant] ?? 0;
        $directory = self::directory($photo, $derivative->processing_version);
        if ($derivative->site_photo_id !== $photo->id || $derivative->status !== SitePhotoDerivative::STATUS_READY
            || $derivative->processing_version !== SitePhotoDerivative::PROCESSING_VERSION
            || $derivative->disk !== 'local' || $derivative->mime_type !== 'image/webp'
            || $derivative->size_bytes < 1 || min($derivative->width, $derivative->height) < 1
            || max($derivative->width, $derivative->height) > $edge || ! is_string($derivative->path)
            || ! preg_match('~\A'.preg_quote($directory, '~').'/[0-9a-f]{32}\.webp\z~', $derivative->path)) {
            return false;
        }
        $file = self::privatePath($derivative->path);
        if ($file === null || ! is_file($file) || ! is_readable($file)) {
            return false;
        }
        clearstatcache(true, $file);
        $header = @getimagesize($file);

        return @filesize($file) === $derivative->size_bytes && $header !== false
            && [$header[0], $header[1], $header[2]] === [$derivative->width, $derivative->height, IMAGETYPE_WEBP];
    }
}
