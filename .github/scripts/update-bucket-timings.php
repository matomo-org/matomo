<?php

/**
 * Writes .github/scripts/bucket-timings.json from the BucketTimingListener files of a CI run, for list-bucket-tests.php.
 *
 * Download the run's "timings-<suite>-<bucket>" artifacts into one directory (gh run download <run-id>
 * --pattern 'timings-*' --dir <dir>), then run: php .github/scripts/update-bucket-timings.php <dir>
 */

declare(strict_types=1);

if ($argc < 2 || !is_dir($argv[1])) {
    fwrite(STDERR, "usage: php update-bucket-timings.php <directory with timings-<suite>-<bucket> folders>\n");
    exit(2);
}

$timings = [];
foreach (glob(rtrim($argv[1], '/') . '/timings-*-*/bucket-timings.tsv') as $file) {
    if (!preg_match('~timings-(\w+)-\d+/bucket-timings\.tsv$~', $file, $match)) {
        continue;
    }
    $suite = $match[1];
    foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        [$path, $seconds] = explode("\t", $line);
        $timings[$suite][$path] = ($timings[$suite][$path] ?? 0) + (float) $seconds;
    }
}

foreach ($timings as $suite => $files) {
    ksort($files);
    $timings[$suite] = array_map(function ($seconds) {
        return round($seconds, 1);
    }, $files);
}
ksort($timings);

$out = __DIR__ . '/bucket-timings.json';
file_put_contents($out, json_encode($timings, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
foreach ($timings as $suite => $files) {
    printf("%s: %d files, %.0f s\n", $suite, count($files), array_sum($files));
}
