<?php

namespace Tests\Unit;

use App\Services\SitePhotoImageProcessor;
use GdImage;
use Illuminate\Filesystem\Filesystem;
use PHPUnit\Framework\TestCase;

class SitePhotoImageProcessorTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();
        if (! extension_loaded('gd') || ! extension_loaded('exif') || ! extension_loaded('fileinfo')
            || ! (gd_info()['JPEG Support'] && gd_info()['PNG Support'] && gd_info()['WebP Support'])) {
            $this->markTestSkipped('GD JPEG/PNG/WebP, EXIF and Fileinfo are required for processor verification.');
        }
        $this->directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'site-photo-processor-'.bin2hex(random_bytes(12));
        mkdir($this->directory, 0700);
    }

    protected function tearDown(): void
    {
        if (isset($this->directory)) {
            (new Filesystem)->deleteDirectory($this->directory);
        }
        parent::tearDown();
    }

    public function test_supported_codecs_resize_landscape_portrait_small_and_extreme_inputs(): void
    {
        foreach ([
            ['jpeg', 4000, 3000, [400, 300], [1600, 1200]],
            ['png', 3000, 4000, [300, 400], [1200, 1600]],
            ['webp', 100, 80, [100, 80], [100, 80]],
            ['png', 8192, 1, [400, 1], [1600, 1]],
            ['jpeg', 4000, 4000, [400, 400], [1600, 1600]],
        ] as [$format, $width, $height, $thumbnail, $preview]) {
            $path = $this->fixture($format, $width, $height);
            $hash = hash_file('sha256', $path);
            $directory = $this->attempt();
            $baseMemory = memory_get_usage();
            memory_reset_peak_usage();
            $started = hrtime(true);
            $results = (new SitePhotoImageProcessor)->process($path, ['thumbnail' => $directory, 'preview' => $directory]);
            $milliseconds = (hrtime(true) - $started) / 1000000;
            $peak = memory_get_peak_usage() - $baseMemory;
            foreach (['thumbnail' => $thumbnail, 'preview' => $preview] as $variant => $dimensions) {
                $result = $results[$variant];
                $this->assertArrayNotHasKey('failure_code', $result);
                $this->assertSame($dimensions, [$result['width'], $result['height']]);
                $this->assertSame($variant, $result['variant']);
                $this->assertSame(1, $result['processing_version']);
                $this->assertSame('image/webp', $result['mime_type']);
                $this->assertSame('image/webp', (new \finfo(FILEINFO_MIME_TYPE))->file($result['path']));
                $this->assertSame(filesize($result['path']), $result['size_bytes']);
                $decoded = imagecreatefromwebp($result['path']);
                $this->assertSame($dimensions, [imagesx($decoded), imagesy($decoded)]);
            }
            $this->assertSame($hash, hash_file('sha256', $path));
            $this->assertCount(2, glob($directory.'/*.webp'));
            if (getenv('S573_IMAGE_METRICS') === '1') {
                fwrite(STDERR, sprintf(
                    "Image sample %s %dx%d input=%d thumbnail=%d preview=%d PHP-managed incremental peak=%d bytes time=%.1fms\n",
                    $format, $width, $height, filesize($path), $results['thumbnail']['size_bytes'], $results['preview']['size_bytes'], $peak, $milliseconds,
                ));
            }
        }
    }

    public function test_all_jpeg_exif_orientations_transform_asymmetric_pixels_and_strip_metadata(): void
    {
        $source = file_get_contents($this->fixture('jpeg', 80, 48));
        $corners = [
            1 => [0, 1, 2, 3], 2 => [1, 0, 3, 2], 3 => [3, 2, 1, 0], 4 => [2, 3, 0, 1],
            5 => [0, 2, 1, 3], 6 => [2, 0, 3, 1], 7 => [3, 1, 2, 0], 8 => [1, 3, 0, 2],
            9 => [0, 1, 2, 3],
        ];
        $colors = [[220, 35, 40], [35, 210, 45], [40, 45, 225], [220, 200, 40]];
        foreach ($corners as $orientation => $expected) {
            $exif = "Exif\0\0II".pack('vVvvvVv', 42, 8, 1, 274, 3, 1, $orientation)."\0\0\0\0\0\0";
            $path = $this->directory.'/orientation-'.$orientation.'.jpg';
            file_put_contents($path, substr($source, 0, 2)."\xff\xe1".pack('n', strlen($exif) + 2).$exif.substr($source, 2));
            $hash = hash_file('sha256', $path);
            $result = (new SitePhotoImageProcessor)->process($path, ['thumbnail' => $this->attempt()])['thumbnail'];
            $this->assertArrayNotHasKey('failure_code', $result);
            $this->assertSame($orientation >= 5 && $orientation <= 8 ? [48, 80] : [80, 48], [$result['width'], $result['height']]);
            $image = imagecreatefromwebp($result['path']);
            foreach ([[8, 8], [imagesx($image) - 9, 8], [8, imagesy($image) - 9], [imagesx($image) - 9, imagesy($image) - 9]] as $index => [$x, $y]) {
                $pixel = imagecolorsforindex($image, imagecolorat($image, $x, $y));
                foreach (['red', 'green', 'blue'] as $channel => $key) {
                    $this->assertEqualsWithDelta($colors[$expected[$index]][$channel], $pixel[$key], 25, "Orientation $orientation, corner $index, $key");
                }
            }
            $this->assertStringNotContainsString('EXIF', file_get_contents($result['path']));
            $this->assertSame($hash, hash_file('sha256', $path));
        }
    }

    public function test_png_and_webp_transparency_survives_resampling(): void
    {
        foreach (['png', 'webp'] as $format) {
            $path = $this->fixture($format, 800, 600, true);
            $result = (new SitePhotoImageProcessor)->process($path, ['thumbnail' => $this->attempt()])['thumbnail'];
            $this->assertArrayNotHasKey('failure_code', $result);
            $image = imagecreatefromwebp($result['path']);
            $this->assertGreaterThanOrEqual(120, imagecolorsforindex($image, imagecolorat($image, 40, 40))['alpha']);
            $semiTransparent = imagecolorsforindex($image, imagecolorat($image, 220, 40));
            $this->assertEqualsWithDelta(63, $semiTransparent['alpha'], 3);
            $this->assertGreaterThan(180, $semiTransparent['red']);
            $this->assertSame(0, imagecolorsforindex($image, imagecolorat($image, 40, 220))['alpha']);
        }
    }

    public function test_invalid_oversized_and_animated_sources_fail_before_producing_any_output(): void
    {
        $png = file_get_contents($this->fixture('png', 32, 32));
        $webp = file_get_contents($this->fixture('webp', 32, 32));
        $jpeg = file_get_contents($this->fixture('jpeg', 32, 32));
        $chunk = static fn (string $tag, string $bytes): string => pack('N', strlen($bytes)).$tag.$bytes.pack('N', crc32($tag.$bytes));
        $pngWithSize = static fn (int $w, int $h): string => substr($png, 0, 8).$chunk('IHDR', pack('NN', $w, $h).substr($png, 24, 5)).substr($png, 33);
        $riffChunk = static fn (string $tag, string $bytes): string => $tag.pack('V', strlen($bytes)).$bytes.(strlen($bytes) % 2 ? "\0" : '');
        $frame = "\0\0\0\0\0\0\x1f\0\0\x1f\0\0\x64\0\0\0".substr($webp, 12);
        $animation = 'WEBP'.$riffChunk('VP8X', "\x02\0\0\0\x1f\0\0\x1f\0\0").$riffChunk('ANIM', str_repeat("\0", 6))
            .str_repeat($riffChunk('ANMF', $frame), 2);
        $animatedWebp = 'RIFF'.pack('V', strlen($animation)).$animation;
        $idat = strpos($png, 'IDAT');
        $compressed = substr($png, $idat + 4, unpack('N', $png, $idat - 4)[1]);
        $frameControl = static fn (int $sequence): string => pack('NNNNNnnCC', $sequence, 32, 32, 0, 0, 1, 10, 0, 0);
        $animatedPng = substr($png, 0, 33).$chunk('acTL', pack('NN', 2, 0))
            .$chunk('fcTL', $frameControl(0)).$chunk('IDAT', $compressed)
            .$chunk('fcTL', $frameControl(1)).$chunk('fdAT', pack('N', 2).$compressed).$chunk('IEND', '');
        $falseCanvas = 'WEBP'.$riffChunk('VP8X', "\0\0\0\0\x02\0\0\x02\0\0").substr($webp, 12);
        $scan = strpos($jpeg, "\xff\xda") + 2;
        $scanHeaderSize = unpack('n', $jpeg, $scan)[1];
        $data = [
            ['text disguised as JPEG', 'unsupported_format'],
            [substr($png, 0, -5), 'invalid_image'],
            [substr($jpeg, 0, -2), 'invalid_image'],
            [substr($jpeg, 0, $scan + $scanHeaderSize)."\xff\xd9", 'decode_failed'],
            [substr($webp, 0, -5), 'invalid_image'],
            [substr($jpeg, 0, 12), 'invalid_image'],
            [$animatedPng, 'unsupported_animation'],
            [$animatedWebp, 'unsupported_animation'],
            ['RIFF'.pack('V', strlen($falseCanvas)).$falseCanvas, 'invalid_image'],
            [$pngWithSize(8193, 1), 'dimension_limit_exceeded'],
            [$pngWithSize(4001, 4000), 'pixel_limit_exceeded'],
            [str_repeat('x', 10 * 1024 * 1024 + 1), 'source_size_exceeded'],
        ];
        $directory = $this->attempt();
        $path = $this->directory.'/claimed-image.jpg';
        foreach ($data as [$bytes, $error]) {
            file_put_contents($path, $bytes);
            $this->assertSame(
                ['thumbnail' => ['failure_code' => $error], 'preview' => ['failure_code' => $error]],
                (new SitePhotoImageProcessor)->process($path, ['thumbnail' => $directory, 'preview' => $directory]),
            );
            $this->assertSame(hash('sha256', $bytes), hash_file('sha256', $path));
        }
        $this->assertSame([], glob($directory.'/*'));
    }

    public function test_attempts_preserve_existing_files_and_clean_only_invalid_output(): void
    {
        $path = $this->fixture('jpeg', 100, 80);
        $hash = hash_file('sha256', $path);
        $directory = $this->attempt();
        file_put_contents($directory.'/unrelated.webp', 'unrelated');
        $failedDirectory = $this->attempt();
        $processor = new class extends SitePhotoImageProcessor
        {
            private int $calls = 0;

            protected function encodeWebp(GdImage $image, $stream, int $quality): bool
            {
                if (++$this->calls === 2) {
                    fwrite($stream, 'incomplete output');

                    return true;
                }

                return parent::encodeWebp($image, $stream, $quality);
            }
        };
        $results = $processor->process($path, ['thumbnail' => $directory, 'preview' => $failedDirectory]);
        $this->assertArrayNotHasKey('failure_code', $results['thumbnail']);
        $this->assertSame(['failure_code' => 'output_validation_failed'], $results['preview']);
        $this->assertSame([], glob($failedDirectory.'/*'));
        $this->assertSame('unrelated', file_get_contents($directory.'/unrelated.webp'));
        $oldHash = hash_file('sha256', $results['thumbnail']['path']);

        $newDirectory = $this->attempt();
        $again = $processor->process($path, ['thumbnail' => $newDirectory, 'preview' => $directory.'/unrelated.webp']);
        $this->assertArrayNotHasKey('failure_code', $again['thumbnail']);
        $this->assertSame(['failure_code' => 'storage_write_failed'], $again['preview']);
        $this->assertNotSame($again['thumbnail']['path'], $results['thumbnail']['path']);
        $this->assertSame($oldHash, hash_file('sha256', $results['thumbnail']['path']));
        $this->assertSame($oldHash, hash_file('sha256', $again['thumbnail']['path']));
        $this->assertSame($hash, hash_file('sha256', $path));
    }

    private function fixture(string $format, int $width, int $height, bool $alpha = false): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        $halfWidth = intdiv($width, 2);
        $halfHeight = intdiv($height, 2);
        $colors = $alpha ? [[0, 0, 0, 127], [230, 35, 40, 63], [35, 210, 45, 0], [230, 210, 40, 0]]
            : [[220, 35, 40, 0], [35, 210, 45, 0], [40, 45, 225, 0], [220, 200, 40, 0]];
        foreach ([[0, 0], [$halfWidth, 0], [0, $halfHeight], [$halfWidth, $halfHeight]] as $index => [$x, $y]) {
            imagefilledrectangle($image, $x, $y, min($width - 1, $x + $halfWidth), min($height - 1, $y + $halfHeight), imagecolorallocatealpha($image, ...$colors[$index]));
        }
        // Deliberately use an unrelated extension to verify detection from bytes.
        $path = $this->directory.'/'.bin2hex(random_bytes(8)).'.fixture';
        ('image'.$format)($image, $path);

        return $path;
    }

    private function attempt(): string
    {
        $path = $this->directory.'/'.bin2hex(random_bytes(8));
        mkdir($path, 0700);

        return $path;
    }
}
