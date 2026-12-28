<?php

namespace App\Services;

use FilesystemIterator;
use Illuminate\Support\Facades\Storage;

/** An attempt-owned workspace. The rendering caller must clean it in a finally block. */
final class DailySiteReportPdfWorkspace
{
    public readonly string $path;

    private readonly string $relative;

    public function __construct()
    {
        $root = Storage::disk('local')->path('daily-report-pdf');
        abort_unless(is_dir($root) || @mkdir($root, 0700, true) || is_dir($root), 503, 'PDF workspace is unavailable.');
        abort_unless(SitePhotoDerivativeFiles::privatePath('daily-report-pdf') !== null, 503, 'PDF workspace is unavailable.');

        $this->relative = 'daily-report-pdf/'.bin2hex(random_bytes(16));
        $path = Storage::disk('local')->path($this->relative);
        abort_unless(@mkdir($path, 0700), 503, 'PDF workspace is unavailable.');
        $canonical = SitePhotoDerivativeFiles::privatePath($this->relative);
        if ($canonical === null) {
            @rmdir($path);
            abort(503, 'PDF workspace is unavailable.');
        }
        $this->path = $canonical;
    }

    public function cleanup(): void
    {
        if (! file_exists($this->path) && ! is_link($this->path)) {
            return;
        }
        abort_unless(SitePhotoDerivativeFiles::privatePath($this->relative) === $this->path, 503, 'PDF workspace cleanup failed.');
        $this->removeDirectory($this->path);
    }

    public static function writeNewFile(string $path, string $contents): void
    {
        $file = @fopen($path, 'xb');
        abort_unless(is_resource($file), 503, 'PDF workspace is unavailable.');
        try {
            abort_unless(fwrite($file, $contents) === strlen($contents) && fflush($file), 503, 'PDF workspace is unavailable.');
        } finally {
            fclose($file);
        }
    }

    /** Measure attempt-owned files without traversing a link or junction. */
    public static function bytes(string $directory): int
    {
        $total = 0;
        foreach (new FilesystemIterator($directory) as $entry) {
            $path = $entry->getPathname();
            clearstatcache(true, $path);
            $canonical = realpath($path);
            // An encoder may delete an intermediate between enumeration and stat.
            if ($canonical === false && ! file_exists($path) && ! is_link($path)) {
                continue;
            }
            abort_unless($canonical === $path && ! is_link($path), 503, 'PDF workspace is unavailable.');
            $total += $entry->isDir() ? self::bytes($path) : (int) @filesize($path);
        }

        return $total;
    }

    private function removeDirectory(string $directory): void
    {
        foreach (new FilesystemIterator($directory) as $entry) {
            $path = $entry->getPathname();
            clearstatcache(true, $path);
            // Never follow an unexpected link or junction during cleanup.
            abort_unless(! is_link($path) && realpath($path) === $path, 503, 'PDF workspace cleanup failed.');
            if ($entry->isDir()) {
                $this->removeDirectory($path);
            } else {
                abort_unless(@unlink($path), 503, 'PDF workspace cleanup failed.');
            }
        }
        abort_unless(@rmdir($directory), 503, 'PDF workspace cleanup failed.');
    }
}
