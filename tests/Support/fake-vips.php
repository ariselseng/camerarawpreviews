#!/usr/bin/env php
<?php

/**
 * Fake stand-in for libvips' `vipsthumbnail`, used only by the unit tests.
 *
 * Invocation expected:
 *   fake <input> --size 4096 --export-profile srgb --rotate -o <out>.jpg[Q=90]
 *
 * Environment:
 *   FAKE_VIPS_MODE    success (default) | fail | empty | notjpeg | crash | sleep
 *   FAKE_VIPS_JPEG    path to the JPEG the fake should write on success
 *   FAKE_VIPS_MARKER  optional path; JSON record of the invocation
 *   FAKE_VIPS_SLEEP   seconds to sleep in `sleep` mode (default 10)
 */

$argv = $_SERVER['argv'] ?? [];
$behavior = getenv('FAKE_VIPS_MODE') ?: 'success';
$marker = getenv('FAKE_VIPS_MARKER') ?: '';
$jpegPath = getenv('FAKE_VIPS_JPEG') ?: '';

$input = '';
for ($i = 1, $n = count($argv); $i < $n; $i++) {
    if ($argv[$i] === '--') {
        $input = $argv[$i + 1] ?? '';
        break;
    }
}
if ($input === '') {
    $input = $argv[1] ?? '';
}

$output = null;
for ($i = 1, $n = count($argv); $i < $n; $i++) {
    if (($argv[$i] === '-o' || $argv[$i] === '--output') && isset($argv[$i + 1])) {
        $output = $argv[$i + 1];
        break;
    }
    if (str_starts_with($argv[$i], '-o=')) {
        $output = substr($argv[$i], 3);
        break;
    }
    if (str_starts_with($argv[$i], '--output=')) {
        $output = substr($argv[$i], strlen('--output='));
        break;
    }
}

if ($marker !== '') {
    $outPathForMode = $output;
    if ($outPathForMode !== null) {
        $bracketPos = strpos($outPathForMode, '[');
        if ($bracketPos !== false) {
            $outPathForMode = substr($outPathForMode, 0, $bracketPos);
        }
    }
    $outputDir = $outPathForMode !== null ? dirname($outPathForMode) : null;
    file_put_contents($marker, json_encode([
        'argv' => $argv,
        'input' => $input,
        'input_realpath' => $input !== '' ? (realpath($input) ?: null) : null,
        'input_is_link' => $input !== '' && is_link($input),
        'output' => $output,
        'output_dir' => $outputDir,
        'output_dir_mode' => ($outputDir !== null && is_dir($outputDir)) ? (fileperms($outputDir) & 0777) : null,
        'behavior' => $behavior,
    ], JSON_UNESCAPED_SLASHES));
}

if ($output === null) {
    fwrite(STDERR, "fake: no output path\n");
    exit(2);
}
$outPath = $output;
$bracket = strpos($outPath, '[');
if ($bracket !== false) {
    $outPath = substr($outPath, 0, $bracket);
}

switch ($behavior) {
    case 'fail':
        fwrite(STDERR, "fake: forced non-zero exit\n");
        exit(1);
    case 'crash':
        fwrite(STDERR, "fake: forced crash\n");
        exit(139);
    case 'empty':
        exit(0);
    case 'notjpeg':
        file_put_contents($outPath, "this is definitely not a JPEG\n");
        exit(0);
    case 'sleep':
        sleep(max(1, (int)(getenv('FAKE_VIPS_SLEEP') ?: 10)));
        break;
    case 'success':
        break;
    default:
        fwrite(STDERR, "fake: unknown FAKE_VIPS_MODE {$behavior}\n");
        exit(3);
}

if ($jpegPath === '' || !is_file($jpegPath)) {
    fwrite(STDERR, "fake: FAKE_VIPS_JPEG is not a file\n");
    exit(3);
}
$jpeg = file_get_contents($jpegPath);
if ($jpeg === false || $jpeg === '') {
    fwrite(STDERR, "fake: cannot read JPEG fixture\n");
    exit(3);
}
if (file_put_contents($outPath, $jpeg) === false) {
    fwrite(STDERR, "fake: cannot write output\n");
    exit(3);
}
exit(0);
