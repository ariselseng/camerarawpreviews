<?php

namespace OCA\CameraRawPreviews\Preview\Support;

/**
 * Renders plain TIFF files with libvips' `vipsthumbnail` command.
 *
 * ImageMagick can segfault inside the PHP-FPM process on some valid TIFFs
 * (for example 16-bit RGB files carrying an IPTC block), taking the worker
 * down with it. Running `vipsthumbnail` in a short-lived child process keeps
 * any decoder crash away from PHP and handles those files reliably. It is an
 * optional helper: when the binary is absent, fails, or times out this class
 * returns null and the existing Imagick fallback runs unchanged.
 *
 * A non-empty CRP_VIPS_PATH is an exclusive absolute-path override used by
 * tests and custom installs. CRP_VIPS_TIMEOUT_SECONDS overrides the default
 * 60 s timeout.
 */
class VipsTiffRenderer
{
    /** Don't hang a preview request forever on a wedged decoder. */
    private const DEFAULT_TIMEOUT_SECONDS = 60;
    /** Long-edge cap for the rendered preview. */
    private const MAX_SIZE = 4096;
    /** JPEG quality for the rendered preview. */
    private const JPEG_QUALITY = 90;
    /** Refuse to accumulate more than this from the renderer. */
    private const MAX_OUTPUT_BYTES = 64 * 1024 * 1024;
    /** Grace period after `timeout`'s own deadline before PHP kills it too. */
    private const TIMEOUT_GRACE_SECONDS = 7.0;
    /** Fixed system directories searched for vipsthumbnail/timeout. */
    private const TRUSTED_BIN_DIRS = ['/usr/bin', '/usr/local/bin', '/bin', '/usr/sbin'];

    /**
     * Render a TIFF to a JPEG with vipsthumbnail.
     *
     * Only paths with a .tif or .tiff extension are handled; camera RAW
     * formats that happen to use a TIFF container are left to their existing
     * extractors. Returns null on any failure so callers can fall back.
     *
     * @param string $path Absolute path to the source TIFF.
     * @return string|null Upright JPEG bytes, or null if no render happened.
     */
    public static function render(string $path): ?string
    {
        if (!self::isPlainTiffPath($path) || !function_exists('proc_open')) {
            return null;
        }
        if (!is_file($path) || !is_readable($path)) {
            return null;
        }

        $bin = self::binaryPath();
        if ($bin === null) {
            return null;
        }

        $realPath = realpath($path);
        if ($realPath === false || !is_file($realPath) || !is_readable($realPath)) {
            return null;
        }

        $tmpDir = self::createTempDir();
        if ($tmpDir === null) {
            return null;
        }
        $out = $tmpDir . '/preview.jpg';
        // Feed vips a safe, fixed symlink name in our private directory so a
        // user filename cannot be parsed as an option or libvips "[...]" spec.
        $safeInput = $tmpDir . '/input.tif';

        try {
            if (!@symlink($realPath, $safeInput)) {
                return null;
            }

            // Pass argv as an array so there is no shell and nothing to
            // quote/escape. Options come before the explicit `--` terminator.
            $vipsArgv = [
                $bin,
                '--size', (string)self::MAX_SIZE,
                '--export-profile', 'srgb',
                '--rotate',
                '-o', $out . '[Q=' . self::JPEG_QUALITY . ']',
                '--', $safeInput,
            ];

            $timeout = self::timeoutSeconds();
            $timeoutBin = self::findTrustedBinary('timeout');
            if ($timeoutBin !== null) {
                $argv = array_merge(
                    [$timeoutBin, '--kill-after=5', (string)$timeout],
                    $vipsArgv
                );
                $deadline = microtime(true) + $timeout + self::TIMEOUT_GRACE_SECONDS;
            } else {
                $argv = $vipsArgv;
                $deadline = microtime(true) + $timeout;
            }

            $exit = self::run($argv, self::childEnvironment($tmpDir), $deadline);
            if ($exit !== 0 || is_link($out) || !is_file($out)) {
                return null;
            }

            $size = @filesize($out);
            if ($size === false || $size <= 0 || $size > self::MAX_OUTPUT_BYTES) {
                return null;
            }

            $blob = @file_get_contents($out);
            if (!is_string($blob) || $blob === '' || strlen($blob) > self::MAX_OUTPUT_BYTES) {
                return null;
            }

            // Trust only a real, decodable JPEG of a sane size.
            $resolution = JpegValidator::getResolution($blob);
            if ($resolution === null || !JpegValidator::canDecode($resolution[0], $resolution[1])) {
                return null;
            }

            return $blob;
        } finally {
            self::removeTempDir($tmpDir);
        }
    }

    /**
     * Whether vipsthumbnail is present and executable.
     */
    public static function isAvailable(): bool
    {
        return function_exists('proc_open') && self::binaryPath() !== null;
    }

    /**
     * Whether this path should go through the vips renderer at all.
     */
    public static function isPlainTiffPath(string $path): bool
    {
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        return $ext === 'tif' || $ext === 'tiff';
    }

    /**
     * Run the renderer to completion, killing it at the deadline.
     *
     * @param string[] $argv
     * @param array<string, string> $env
     * @return int Child exit code, or -1 if it could not be started or timed out.
     */
    private static function run(array $argv, array $env, float $deadline): int
    {
        // vips writes its output to a file. Discard stdout/stderr so it can
        // never block on a full pipe and no pipe-draining loop is needed.
        $descriptors = [
            0 => ['file', '/dev/null', 'r'],
            1 => ['file', '/dev/null', 'w'],
            2 => ['file', '/dev/null', 'w'],
        ];

        $pipes = [];
        $proc = @proc_open($argv, $descriptors, $pipes, null, $env);
        if (!is_resource($proc)) {
            return -1;
        }

        while (true) {
            $status = proc_get_status($proc);
            if (!$status['running']) {
                // The first status observation after exit has the real code;
                // proc_close() would return -1 afterwards.
                $exit = $status['exitcode'];
                proc_close($proc);
                return $exit;
            }
            if (microtime(true) >= $deadline) {
                proc_terminate($proc, 9);
                proc_close($proc);
                return -1;
            }
            usleep(20000); // 20ms
        }
    }

    /**
     * Environment for the child: single-threaded vips and private temp dir.
     *
     * @return array<string, string>
     */
    private static function childEnvironment(string $tmpDir): array
    {
        $env = getenv();
        if (!is_array($env)) {
            $env = [];
        }
        if (!isset($env['PATH'])) {
            $env['PATH'] = '/usr/local/bin:/usr/bin:/bin:/usr/sbin:/sbin';
        }
        $env['VIPS_CONCURRENCY'] = '1';
        $env['TMPDIR'] = $tmpDir;
        return $env;
    }

    /**
     * Resolve the vipsthumbnail binary, or null when none is usable.
     */
    private static function binaryPath(): ?string
    {
        $env = getenv('CRP_VIPS_PATH');
        if (is_string($env) && $env !== '') {
            $path = trim($env);
            if ($path === '' || $path[0] !== '/') {
                return null;
            }
            return (is_file($path) && is_executable($path)) ? $path : null;
        }

        return self::findTrustedBinary('vipsthumbnail');
    }

    /**
     * Find a system binary in fixed, trusted directories (never PATH).
     */
    private static function findTrustedBinary(string $name): ?string
    {
        if (str_contains($name, '/') || $name === '' || $name === '.' || $name === '..') {
            return null;
        }
        foreach (self::TRUSTED_BIN_DIRS as $dir) {
            $candidate = rtrim($dir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $name;
            if (is_file($candidate) && is_executable($candidate)) {
                return $candidate;
            }
        }
        return null;
    }

    /**
     * Create an owner-only directory under the system temp directory.
     */
    private static function createTempDir(): ?string
    {
        $base = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR);
        for ($i = 0; $i < 3; $i++) {
            try {
                $suffix = bin2hex(random_bytes(16));
            } catch (\Throwable $e) {
                return null;
            }
            $dir = $base . DIRECTORY_SEPARATOR . 'crp-vips-' . $suffix;
            if (@mkdir($dir, 0700)) {
                @chmod($dir, 0700);
                return $dir;
            }
        }
        return null;
    }

    /**
     * Remove our private temp directory and anything the child left inside.
     */
    private static function removeTempDir(string $dir): void
    {
        if (is_link($dir)) {
            @unlink($dir);
            return;
        }
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $child = $dir . DIRECTORY_SEPARATOR . $entry;
            if (is_dir($child) && !is_link($child)) {
                self::removeTempDir($child);
            } else {
                @unlink($child);
            }
        }
        @rmdir($dir);
    }

    /**
     * Timeout in seconds; env override lets tests exercise the timeout path.
     */
    private static function timeoutSeconds(): float
    {
        $env = getenv('CRP_VIPS_TIMEOUT_SECONDS');
        if (is_string($env) && $env !== '' && is_numeric($env) && (float)$env > 0) {
            return (float)$env;
        }
        return self::DEFAULT_TIMEOUT_SECONDS;
    }
}
