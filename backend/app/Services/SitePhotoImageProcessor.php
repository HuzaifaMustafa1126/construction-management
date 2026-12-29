<?php

namespace App\Services;

use App\Models\SitePhotoDerivative;
use GdImage;
use RuntimeException;

class SitePhotoImageProcessor
{
    private const MAX_BYTES = 10 * 1024 * 1024;

    private const MAX_EDGE = 8192;

    private const MAX_PIXELS = 16000000;

    private const VARIANTS = [
        SitePhotoDerivative::VARIANT_THUMBNAIL => [400, 78],
        SitePhotoDerivative::VARIANT_PREVIEW => [1600, 84],
    ];

    /**
     * Accept only server-resolved local paths. The caller supplies private,
     * attempt-owned directories keyed by variant and owns successful outputs.
     *
     * @param  array<string, string>  $outputDirectories
     * @return array<string, array{variant: string, path: string, mime_type: string, size_bytes: int, width: int, height: int, processing_version: int}|array{failure_code: string}>
     */
    public function process(string $originalPath, array $outputDirectories): array
    {
        if ($outputDirectories === []) {
            return [];
        }

        try {
            $source = $this->source($originalPath)['image'];
        } catch (RuntimeException $exception) {
            return array_fill_keys(array_keys($outputDirectories), ['failure_code' => $exception->getMessage()]);
        }

        $results = [];
        foreach ($outputDirectories as $variant => $directory) {
            if (! isset(self::VARIANTS[$variant])) {
                $results[$variant] = ['failure_code' => 'unsupported_variant'];

                continue;
            }

            try {
                $results[$variant] = $this->generate($source, $variant, $directory);
            } catch (RuntimeException $exception) {
                $results[$variant] = ['failure_code' => $exception->getMessage()];
            }
        }

        return $results;
    }

    /** Prepare an attempt-owned PDF image with the same bounded source validation. */
    public function preparePdf(string $originalPath, string $directory): array
    {
        try {
            $source = $this->source($originalPath);
            // JPEG is opaque. PNG and WebP may contain alpha, so retain it in PNG.
            $mime = $source['mime'] === 'image/jpeg' ? 'image/jpeg' : 'image/png';

            return $this->generate($source['image'], SitePhotoDerivative::VARIANT_PREVIEW, $directory, $mime);
        } catch (RuntimeException $exception) {
            return ['failure_code' => $exception->getMessage()];
        }
    }

    /**
     * Shared bounded decoder for server-resolved local files. Consumers may
     * tighten the original photograph limits, never raise them.
     *
     * @return array{image: GdImage, mime: string}
     */
    public function source(string $path, int $maxBytes = self::MAX_BYTES, int $maxEdge = self::MAX_EDGE, int $maxPixels = self::MAX_PIXELS): array
    {
        $path = stream_is_local($path) ? realpath($path) : false;
        if ($path === false || ! is_file($path)) {
            throw new RuntimeException('source_missing');
        }
        if (! is_readable($path)) {
            throw new RuntimeException('source_unreadable');
        }
        clearstatcache(true, $path);
        $size = $this->withoutWarnings(fn () => filesize($path));
        if ($size === false) {
            throw new RuntimeException('source_unreadable');
        }
        if ($size > min(self::MAX_BYTES, $maxBytes)) {
            throw new RuntimeException('source_size_exceeded');
        }
        $bytes = $this->withoutWarnings(fn () => file_get_contents($path, length: $size + 1));
        if ($bytes === false || strlen($bytes) !== $size) {
            throw new RuntimeException('source_unreadable');
        }
        if (! extension_loaded('gd')) {
            throw new RuntimeException('gd_unavailable');
        }
        if (! extension_loaded('fileinfo') || ! function_exists('imagewebp') || ! function_exists('imagecreatefromwebp')) {
            throw new RuntimeException('codec_unavailable');
        }

        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        $format = match ($mime) {
            'image/jpeg' => [IMAGETYPE_JPEG, 'imagecreatefromjpeg'],
            'image/png' => [IMAGETYPE_PNG, 'imagecreatefrompng'],
            'image/webp' => [IMAGETYPE_WEBP, 'imagecreatefromwebp'],
            default => throw new RuntimeException($mime === 'application/octet-stream' || $bytes === '' ? 'invalid_image' : 'unsupported_format'),
        };
        $header = $this->withoutWarnings(fn () => getimagesizefromstring($bytes));
        if ($header === false || $header[2] !== $format[0] || $header['mime'] !== $mime || min($header[0], $header[1]) < 1) {
            throw new RuntimeException('invalid_image');
        }
        if (max($header[0], $header[1]) > min(self::MAX_EDGE, $maxEdge)) {
            throw new RuntimeException('dimension_limit_exceeded');
        }
        if (min(self::MAX_PIXELS, $maxPixels) < $header[0] * $header[1]) {
            throw new RuntimeException('pixel_limit_exceeded');
        }
        if (! function_exists($format[1])) {
            throw new RuntimeException('codec_unavailable');
        }

        $this->validateContainer($bytes, $mime, [$header[0], $header[1]]);
        $image = $this->decodeSource($bytes, $mime, $path);
        unset($bytes);
        if (! $image instanceof GdImage || imagesx($image) !== $header[0] || imagesy($image) !== $header[1]) {
            throw new RuntimeException('decode_failed');
        }

        return ['image' => $mime === 'image/jpeg' ? $this->orientJpeg($image, $path) : $image, 'mime' => $mime];
    }

    private function decodeSource(string $bytes, string $mime, string $path): GdImage|false
    {
        if ($mime !== 'image/jpeg') {
            return $this->withoutWarnings(fn () => imagecreatefromstring($bytes));
        }

        // Bundled GD normally ignores libjpeg warnings, including premature end of data.
        $previous = ini_set('gd.jpeg_ignore_warning', '0');
        if ($previous === false) {
            throw new RuntimeException('codec_unavailable');
        }
        try {
            return $this->withoutWarnings(fn () => imagecreatefromjpeg($path));
        } finally {
            ini_set('gd.jpeg_ignore_warning', $previous);
        }
    }

    private function validateContainer(string $bytes, string $mime, array $dimensions): void
    {
        if ($mime === 'image/jpeg') {
            if (! str_ends_with($bytes, "\xff\xd9")) {
                throw new RuntimeException('invalid_image');
            }

            return;
        }

        $length = strlen($bytes);
        $png = $mime === 'image/png';
        if (! $png && ($length < 12 || unpack('V', $bytes, 4)[1] + 8 !== $length)) {
            throw new RuntimeException('invalid_image');
        }

        // Walk chunk boundaries, never compressed pixels. The input is already byte-bounded.
        $offset = $png ? 8 : 12;
        $overhead = $png ? 12 : 8;
        $foundFrame = false;
        while ($offset + $overhead <= $length) {
            $type = substr($bytes, $offset + ($png ? 4 : 0), 4);
            $size = unpack($png ? 'N' : 'V', $bytes, $offset + ($png ? 0 : 4))[1];
            $next = $offset + $overhead + $size + ($png ? 0 : $size % 2);
            if ($next > $length) {
                throw new RuntimeException('invalid_image');
            }
            if (($png && $type === 'acTL') || (! $png && (in_array($type, ['ANIM', 'ANMF'], true)
                || ($type === 'VP8X' && $size > 0 && (ord($bytes[$offset + 8]) & 2) !== 0)))) {
                throw new RuntimeException('unsupported_animation');
            }
            if ($png && $type === 'IEND' && $size === 0 && $next === $length) {
                return;
            }
            if (! $png && in_array($type, ['VP8 ', 'VP8L'], true)) {
                if ($foundFrame || $this->webpDimensions($type, substr($bytes, $offset + 8, min($size, 10))) !== $dimensions) {
                    throw new RuntimeException('invalid_image');
                }
                $foundFrame = true;
            }
            $offset = $next;
        }
        if ($png || ! $foundFrame || $offset !== $length) {
            throw new RuntimeException('invalid_image');
        }
    }

    private function webpDimensions(string $type, string $header): ?array
    {
        if ($type === 'VP8L' && strlen($header) >= 5 && $header[0] === "\x2f") {
            $bits = unpack('V', $header, 1)[1];

            return [1 + ($bits & 0x3FFF), 1 + (($bits >> 14) & 0x3FFF)];
        }
        if ($type === 'VP8 ' && strlen($header) >= 10 && substr($header, 3, 3) === "\x9d\x01\x2a") {
            $dimensions = unpack('vwidth/vheight', $header, 6);

            return [$dimensions['width'] & 0x3FFF, $dimensions['height'] & 0x3FFF];
        }

        return null;
    }

    private function orientJpeg(GdImage $image, string $path): GdImage
    {
        $exif = function_exists('exif_read_data')
            ? $this->withoutWarnings(fn () => exif_read_data($path, 'IFD0'))
            : false;
        $orientation = $exif['Orientation'] ?? 1;
        $flip = match ($orientation) {
            2, 5, 7 => IMG_FLIP_HORIZONTAL,
            4 => IMG_FLIP_VERTICAL,
            default => null,
        };
        $angle = match ($orientation) {
            3 => 180,
            5, 8 => 90,
            6, 7 => -90,
            default => 0,
        };
        if ($flip !== null && ! imageflip($image, $flip)) {
            throw new RuntimeException('resize_failed');
        }
        if ($angle !== 0) {
            $rotated = $this->withoutWarnings(fn () => imagerotate($image, $angle, 0));
            if (! $rotated instanceof GdImage) {
                throw new RuntimeException('resize_failed');
            }

            return $rotated;
        }

        return $image;
    }

    private function generate(GdImage $source, string $variant, string $directory, string $mime = 'image/webp'): array
    {
        $directory = stream_is_local($directory) ? realpath($directory) : false;
        if ($directory === false || ! is_dir($directory)) {
            throw new RuntimeException('storage_write_failed');
        }

        [$edge, $quality] = self::VARIANTS[$variant];
        $sourceWidth = imagesx($source);
        $sourceHeight = imagesy($source);
        $scale = min(1, $edge / max($sourceWidth, $sourceHeight));
        $width = max(1, (int) round($sourceWidth * $scale));
        $height = max(1, (int) round($sourceHeight * $scale));
        $canvas = imagecreatetruecolor($width, $height);
        if (! $canvas instanceof GdImage || ! imagealphablending($canvas, false) || ! imagesavealpha($canvas, true)
            || ! imagecopyresampled($canvas, $source, 0, 0, 0, 0, $width, $height, $sourceWidth, $sourceHeight)) {
            throw new RuntimeException('resize_failed');
        }

        [$extension, $type, $decoder] = match ($mime) {
            'image/jpeg' => ['jpg', IMAGETYPE_JPEG, 'imagecreatefromjpeg'],
            'image/png' => ['png', IMAGETYPE_PNG, 'imagecreatefrompng'],
            'image/webp' => ['webp', IMAGETYPE_WEBP, 'imagecreatefromwebp'],
        };
        $path = $directory.DIRECTORY_SEPARATOR.bin2hex(random_bytes(16)).'.'.$extension;
        $stream = $this->withoutWarnings(fn () => fopen($path, 'x+b'));
        if ($stream === false) {
            throw new RuntimeException('storage_write_failed');
        }
        $valid = false;
        try {
            $encoded = match ($mime) {
                'image/jpeg' => $this->withoutWarnings(fn () => imagejpeg($canvas, $stream, 85)),
                'image/png' => $this->withoutWarnings(fn () => imagepng($canvas, $stream, 6)),
                'image/webp' => $this->encodeWebp($canvas, $stream, $quality),
            };
            unset($canvas);
            $flushed = fflush($stream);
            fclose($stream);
            if (! $encoded || ! $flushed) {
                throw new RuntimeException('encode_failed');
            }

            clearstatcache(true, $path);
            $size = $this->withoutWarnings(fn () => filesize($path));
            $header = $this->withoutWarnings(fn () => getimagesize($path));
            if (! is_readable($path) || $size === false || $size < 1
                || $this->withoutWarnings(fn () => (new \finfo(FILEINFO_MIME_TYPE))->file($path)) !== $mime
                || $header === false || [$header[0], $header[1], $header[2]] !== [$width, $height, $type]
                || max($width, $height) > $edge
                || ! $this->withoutWarnings(fn () => $decoder($path)) instanceof GdImage) {
                throw new RuntimeException('output_validation_failed');
            }
            $valid = true;

            return [
                'variant' => $variant, 'path' => $path, 'mime_type' => $mime,
                'size_bytes' => $size, 'width' => $width, 'height' => $height,
                'processing_version' => SitePhotoDerivative::PROCESSING_VERSION,
            ];
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
            if (! $valid && ! $this->withoutWarnings(fn () => unlink($path))) {
                throw new RuntimeException('storage_cleanup_failed');
            }
        }
    }

    /** @param resource $stream */
    protected function encodeWebp(GdImage $image, $stream, int $quality): bool
    {
        return $this->withoutWarnings(fn () => imagewebp($image, $stream, $quality));
    }

    private function withoutWarnings(callable $operation): mixed
    {
        $warned = false;
        set_error_handler(static function () use (&$warned): bool {
            $warned = true;

            return true;
        }, E_WARNING | E_NOTICE);

        try {
            $result = $operation();

            return $warned ? false : $result;
        } finally {
            restore_error_handler();
        }
    }
}
