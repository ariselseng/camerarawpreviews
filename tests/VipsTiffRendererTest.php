<?php

namespace OCA\CameraRawPreviews\Tests;

use OCA\CameraRawPreviews\Preview\Support\VipsTiffRenderer;
use OCA\CameraRawPreviews\PreviewExtractor;
use PHPUnit\Framework\TestCase;

if (!class_exists(VipsTiffRenderer::class)) {
    require_once __DIR__ . '/../lib/PreviewExtractor.php';
}

/**
 * Tests for the out-of-process vips TIFF renderer.
 */
class VipsTiffRendererTest extends TestCase
{
    /** @var string[] */
    private array $tmpFiles = [];

    /** @var string[] */
    private array $tmpDirs = [];

    /** @var array<string, string|false> */
    private array $savedEnv = [];

    protected function setUp(): void
    {
        foreach ([
            'CRP_VIPS_PATH',
            'CRP_VIPS_TIMEOUT_SECONDS',
            'FAKE_VIPS_MODE',
            'FAKE_VIPS_JPEG',
            'FAKE_VIPS_MARKER',
            'FAKE_VIPS_SLEEP',
        ] as $name) {
            $this->savedEnv[$name] = getenv($name);
            putenv($name);
        }
        parent::setUp();
    }

    protected function tearDown(): void
    {
        foreach ($this->savedEnv as $name => $value) {
            if ($value === false) {
                putenv($name);
            } else {
                putenv($name . '=' . $value);
            }
        }
        $this->savedEnv = [];

        foreach ($this->tmpFiles as $file) {
            if (is_file($file) || is_link($file)) {
                @unlink($file);
            }
        }
        $this->tmpFiles = [];

        foreach ($this->tmpDirs as $dir) {
            if (!is_dir($dir)) {
                continue;
            }
            foreach (glob($dir . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($dir);
        }
        $this->tmpDirs = [];

        parent::tearDown();
    }

    public function testPlainTiffIsRenderedWithVips(): void
    {
        $fakeJpeg = $this->makeJpeg(320, 240);
        $this->fakeVips('success', $fakeJpeg);
        $path = $this->writeTif();

        $result = PreviewExtractor::extractPreview($path, $method);

        $this->assertSame($fakeJpeg, $result);
        $this->assertSame('vips TIFF render', $method);

        $marker = $this->marker();
        $this->assertNotNull($marker, 'vipsthumbnail must have been invoked');
        $this->assertTrue($marker['input_is_link'] ?? false, 'vips must get a safe symlink name');
        $this->assertSame(realpath($path), $marker['input_realpath'] ?? null);
        $this->assertStringEndsWith('/input.tif', (string)$marker['input']);
        $this->assertSame(0700, $marker['output_dir_mode'] ?? null);
        $this->assertContains('--size', $marker['argv']);
        $this->assertContains('4096', $marker['argv']);
        $this->assertContains('--export-profile', $marker['argv']);
        $this->assertContains('srgb', $marker['argv']);
        $this->assertContains('--rotate', $marker['argv']);
        $this->assertContains('--', $marker['argv']);
        $this->assertStringEndsWith('.jpg[Q=90]', (string)$marker['output']);
        $this->assertFileDoesNotExist(
            $this->outputPath($marker),
            'The temp output must be removed after a successful render'
        );
        $this->assertDirectoryDoesNotExist((string)$marker['output_dir']);
    }

    public function testVipsFailureFallsBackToImagick(): void
    {
        if (!extension_loaded('imagick') || count(\Imagick::queryFormats('TIFF')) === 0) {
            $this->markTestSkipped('Imagick with TIFF support is not installed');
        }

        $this->fakeVips('fail');
        $path = $this->writeImagickTif();

        $result = PreviewExtractor::extractPreview($path, $method);

        $this->assertNotNull($result, 'A failed vips render must still use the Imagick fallback');
        $this->assertSame('Imagick TIFF render', $method);
        $info = getimagesizefromstring($result);
        $this->assertNotFalse($info);
        $this->assertSame(IMAGETYPE_JPEG, $info[2]);
        $this->assertNotNull($this->marker(), 'vips must have been attempted first');
    }

    public function testNonTiffExtensionsAreNotPassedToVips(): void
    {
        $this->fakeVips('success', $this->makeJpeg(200, 150));
        $path = $this->writeTmp(TiffPathStub::bytes());
        $nef = $path . '.nef';
        rename($path, $nef);
        $this->tmpFiles[] = $nef;

        $this->assertNull(VipsTiffRenderer::render($nef));
        $this->assertNull($this->marker(), 'vips must not be called for RAW extensions');
    }

    public function testMissingVipsReturnsNull(): void
    {
        putenv('CRP_VIPS_PATH=/no/such/vipsthumbnail');
        $this->assertFalse(VipsTiffRenderer::isAvailable());

        $path = $this->writeTif();
        $this->assertNull(VipsTiffRenderer::render($path));
    }

    public function testVipsNonJpegOutputIsRejected(): void
    {
        $this->fakeVips('notjpeg');
        $path = $this->writeTif();

        $this->assertNull(VipsTiffRenderer::render($path));
        $out = $this->markerOutputPath();
        $this->assertNotNull($out);
        $this->assertFileDoesNotExist($out, 'Temp output must be removed on validation failure');
    }

    public function testVipsTimeoutKillsRendererAndReturnsNull(): void
    {
        $this->fakeVips('sleep');
        putenv('FAKE_VIPS_SLEEP=10');
        putenv('CRP_VIPS_TIMEOUT_SECONDS=1');
        $path = $this->writeTif();

        $start = microtime(true);
        $result = VipsTiffRenderer::render($path);
        $elapsed = microtime(true) - $start;

        $this->assertNull($result);
        $this->assertLessThan(6.0, $elapsed, 'The renderer must be killed at the timeout');
        $this->assertNotNull($this->marker(), 'The fake renderer must have been started');
        $marker = $this->marker();
        $this->assertNotNull($marker);
        $out = $this->outputPath($marker);
        $this->assertFileDoesNotExist($out, 'Temp output must be removed after timeout');
        $this->assertDirectoryDoesNotExist((string)($marker['output_dir'] ?? ''));
    }

    public function testPathLookupCannotHijackVips(): void
    {
        $dir = sys_get_temp_dir() . '/crp fake path ' . bin2hex(random_bytes(4));
        mkdir($dir, 0700, true);
        $this->tmpDirs[] = $dir;
        $script = $dir . '/vipsthumbnail';
        copy(__DIR__ . '/Support/fake-vips.php', $script);
        chmod($script, 0755);

        $savedPath = getenv('PATH');
        putenv('PATH=' . $dir);
        try {
            $resolve = new \ReflectionMethod(VipsTiffRenderer::class, 'binaryPath');
            $resolved = $resolve->invoke(null);
            $this->assertNotSame($script, $resolved, 'vips must never be resolved via PATH');
            if (is_string($resolved)) {
                $this->assertStringStartsWith('/usr/', $resolved);
            }
        } finally {
            if ($savedPath === false) {
                putenv('PATH');
            } else {
                putenv('PATH=' . $savedPath);
            }
        }
    }

    public function testVipsPathWithSpaceIsPassedWithoutShell(): void
    {
        $dir = sys_get_temp_dir() . '/crp vips ' . bin2hex(random_bytes(4));
        mkdir($dir, 0700, true);
        $this->tmpDirs[] = $dir;
        $script = $dir . '/vips script.php';
        copy(__DIR__ . '/Support/fake-vips.php', $script);
        chmod($script, 0755);

        $fakeJpeg = $this->makeJpeg(200, 150);
        $this->installFakeVips($script, 'success', $fakeJpeg);
        $path = $this->writeTif();

        $this->assertSame($fakeJpeg, VipsTiffRenderer::render($path));
    }

    // -------------------------------------------------------------------------

    private function writeTif(): string
    {
        $path = $this->tempPath() . '.tif';
        file_put_contents($path, TiffPathStub::bytes());
        $this->tmpFiles[] = $path;
        return $path;
    }

    private function writeImagickTif(): string
    {
        $path = $this->tempPath() . '.tif';
        $imagick = new \Imagick();
        $imagick->newImage(320, 240, new \ImagickPixel('rgb(30,90,160)'));
        $imagick->setImageFormat('tiff');
        $imagick->writeImage($path);
        $imagick->clear();
        $this->tmpFiles[] = $path;
        return $path;
    }

    private function tempPath(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'crp_vips_');
        $this->tmpFiles[] = $path;
        return $path;
    }

    private function writeTmp(string $data): string
    {
        $path = $this->tempPath();
        file_put_contents($path, $data);
        return $path;
    }

    private function makeJpeg(int $width, int $height): string
    {
        $img = imagecreatetruecolor($width, $height);
        imagefilledrectangle($img, 0, 0, $width, $height, imagecolorallocate($img, 30, 90, 160));
        ob_start();
        imagejpeg($img, null, 90);
        $data = ob_get_clean();
        return $data;
    }

    private function copyFakeScript(): string
    {
        $src = __DIR__ . '/Support/fake-vips.php';
        $dst = tempnam(sys_get_temp_dir(), 'crp_fake_vips_');
        copy($src, $dst);
        chmod($dst, 0755);
        $this->tmpFiles[] = $dst;
        return $dst;
    }

    private function fakeVips(string $mode = 'success', ?string $jpeg = null): void
    {
        $this->installFakeVips($this->copyFakeScript(), $mode, $jpeg);
    }

    private function installFakeVips(string $script, string $mode = 'success', ?string $jpeg = null): void
    {
        $jpegPath = $this->writeTmp($jpeg ?? $this->makeJpeg(200, 150));
        $marker = $this->tempPath();
        @unlink($marker);
        $this->tmpFiles[] = $marker;

        putenv('CRP_VIPS_PATH=' . $script);
        putenv('FAKE_VIPS_MODE=' . $mode);
        putenv('FAKE_VIPS_JPEG=' . $jpegPath);
        putenv('FAKE_VIPS_MARKER=' . $marker);
    }

    private function marker(): ?array
    {
        $path = getenv('FAKE_VIPS_MARKER');
        if (!is_string($path) || $path === '' || !is_file($path)) {
            return null;
        }
        $data = json_decode((string)file_get_contents($path), true);
        return is_array($data) ? $data : null;
    }

    private function markerOutputPath(): ?string
    {
        $marker = $this->marker();
        return $marker !== null ? $this->outputPath($marker) : null;
    }

    private function outputPath(array $marker): string
    {
        $out = (string)($marker['output'] ?? '');
        $bracket = strpos($out, '[');
        return $bracket === false ? $out : substr($out, 0, $bracket);
    }
}

/**
 * Minimal valid TIFF header bytes for fixtures that never reach a real decoder.
 */
final class TiffPathStub
{
    public static function bytes(): string
    {
        return "II\x2A\x00\x08\x00\x00\x00" . str_repeat("\x00", 512);
    }
}
