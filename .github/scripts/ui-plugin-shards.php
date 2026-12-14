<?php

/**
 * Prototype: builds the UI-plugins job matrix. Splits the longest plugins by spec (suite title) and packs
 * the remaining plugins into shared jobs by their CI timings, so small plugins don't each pay a job's setup.
 *
 * Usage: php ui-plugin-shards.php <timings.json> < plugin-list
 */

const SETUP_SECONDS = 130;   // per-job setup measured in CI logs (checkout, services, prepare)
const SHARD_SECONDS = 420;   // test seconds per packed job

const SPLITS = [
    'TagManager' => [
        ['ContainerTag', 'ContainerVersion', 'EmptySite_MTM_MultipleContainers', 'EmptySite_MTM_SingleSiteSingleContainer', 'EmptySite_React'],
        ['ContainerDashboard', 'ContainerTrigger', 'ContainerVariable', 'Container', 'TagManager'],
    ],
    'CoreHome' => [
        ['DataTable', 'Notifications', 'ReportExportPopover', 'WhatIsNew', 'AjaxHelperSessionTimeout'],
        ['BroadcastPropagateNewPage', 'ChangeTitle', 'SingleMetricView', 'TooltipContent', 'VersionInfoHeaderMessage'],
    ],
    'SegmentEditor' => [
        ['SegmentManagementPageTest', 'UnprocessedSegmentTest'],
        ['SegmentComparison', 'SegmentSelectorEditorTest'],
    ],
];

$timings = json_decode((string) file_get_contents($argv[1]), true) ?: [];
$plugins = array_values(array_filter(array_map('trim', explode("\n", stream_get_contents(STDIN)))));

$jobs = [];
$rest = [];
foreach ($plugins as $plugin) {
    $seconds = max(20, ($timings[$plugin] ?? 300) - SETUP_SECONDS);
    if (isset(SPLITS[$plugin])) {
        foreach (SPLITS[$plugin] as $i => $specs) {
            $jobs[] = ['name' => $plugin . ' ' . ($i + 1), 'plugins' => $plugin, 'specs' => implode(' ', $specs), 'seconds' => $seconds / count(SPLITS[$plugin])];
        }
    } else {
        $rest[$plugin] = $seconds;
    }
}

arsort($rest);
$binCount = max(1, (int) ceil(array_sum($rest) / SHARD_SECONDS));
$bins = array_fill(0, $binCount, ['plugins' => [], 'seconds' => 0]);
foreach ($rest as $plugin => $seconds) {
    usort($bins, fn($a, $b) => $a['seconds'] <=> $b['seconds']);
    $bins[0]['plugins'][] = $plugin;
    $bins[0]['seconds'] += $seconds;
}
foreach ($bins as $bin) {
    $jobs[] = ['name' => implode(', ', $bin['plugins']), 'plugins' => implode(' ', $bin['plugins']), 'specs' => '', 'seconds' => $bin['seconds']];
}

usort($jobs, fn($a, $b) => $b['seconds'] <=> $a['seconds']);
$include = array_map(fn($job) => [
    'name' => strlen($job['name']) > 60 ? substr($job['name'], 0, 57) . '...' : $job['name'],
    'first' => explode(' ', $job['plugins'])[0],
    'others' => implode(' ', array_slice(explode(' ', $job['plugins']), 1)),
    'plugins' => $job['plugins'],
    'specs' => $job['specs'],
    'redis' => in_array('QueuedTracking', explode(' ', $job['plugins']), true),
], $jobs);

fwrite(STDERR, sprintf("%d plugins -> %d jobs\n", count($plugins), count($include)));
foreach ($jobs as $job) {
    fwrite(STDERR, sprintf("  %4d s  %s%s\n", $job['seconds'], $job['plugins'], $job['specs'] ? " [{$job['specs']}]" : ''));
}
echo json_encode(['include' => $include]);
