<?php

/**
 * Line coverage of the files the plugin ships, over the plugin's own tests.
 * Run, with PCOV installed, or Xdebug in coverage mode:
 *
 *   php -d xdebug.mode=coverage agent/tests/coverage.php
 *
 * or, where php.ini does not load Xdebug:
 *
 *   ROLLCALL_XDEBUG=/path/to/xdebug.so php -d zend_extension=/path/to/xdebug.so \
 *       -d xdebug.mode=coverage agent/tests/coverage.php
 *
 * It runs run.php and every file under cases/ in a process of its own, as run.php does, and
 * prints for each shipped file the lines run and the lines never run. Exit status 2 means it
 * could not measure; that is not a result.
 */
if (isset($argv[1]) && $argv[1] === '--collect') {
    // The child: collect while one test file runs, and write the result when it ends.
    [, , $test, $report] = $argv;
    if (function_exists('pcov\\start')) {
        \pcov\start();
    } else {
        xdebug_start_code_coverage(XDEBUG_CC_UNUSED | XDEBUG_CC_DEAD_CODE);
    }
    register_shutdown_function(static function () use ($report) {
        $data = function_exists('pcov\\collect') ? \pcov\collect() : xdebug_get_code_coverage();
        file_put_contents($report, json_encode($data));
    });
    define('ROLLCALL_TEST_COVERAGE', true);
    require $test;

    return;
}

$pcov = function_exists('pcov\\start');
if (! $pcov && ! (function_exists('xdebug_start_code_coverage') && in_array('coverage', (array) xdebug_info('mode'), true))) {
    fwrite(STDERR, "No coverage driver: install PCOV, or load Xdebug with -d xdebug.mode=coverage.\n");
    exit(2);
}

$root = str_replace(DIRECTORY_SEPARATOR, '/', dirname(__DIR__));
// A child starts from php.ini alone. Where Xdebug is loaded with -d instead, name its file in
// ROLLCALL_XDEBUG so that each child loads it too.
$flags = '';
if ($pcov) {
    // PCOV otherwise picks a directory of its own, which need not hold the plugin.
    $flags = ' -d pcov.directory='.escapeshellarg($root);
} else {
    $library = getenv('ROLLCALL_XDEBUG');
    $flags = ($library === false ? '' : ' -d zend_extension='.escapeshellarg($library)).' -d xdebug.mode=coverage';
}

$cases = preg_grep('/\.php$/', (array) scandir(__DIR__.'/cases'));
if ($cases === []) {
    fwrite(STDERR, "No files under cases/.\n");
    exit(2);
}
$tests = [__DIR__.'/run.php'];
foreach ($cases as $name) {
    $tests[] = __DIR__.'/cases/'.$name;
}
$hits = [];
foreach ($tests as $test) {
    $report = tempnam(sys_get_temp_dir(), 'rollcall-cov');
    $output = [];
    exec(escapeshellarg(PHP_BINARY).$flags.' '.escapeshellarg(__FILE__).' --collect '.escapeshellarg($test).' '.escapeshellarg($report).' 2>&1', $output, $status);
    echo implode("\n", $output), "\n";
    $data = json_decode((string) file_get_contents($report), true);
    unlink($report);
    // A file that stopped early with status 0 has not run what it measures.
    $totals = preg_match('/^\d+ passed, 0 failed$/', (string) end($output)) === 1;
    if ($status !== 0 || ! $totals || ! is_array($data) || $data === []) {
        fwrite(STDERR, "Could not measure {$test} (status {$status}).\n");
        exit(2);
    }
    foreach ($data as $file => $lines) {
        $file = str_replace(DIRECTORY_SEPARATOR, '/', $file);
        foreach ($lines as $line => $count) {
            // PCOV and Xdebug both give a positive count for a line that ran and -1 for one that did not;
            // Xdebug's -2 is a line that cannot run.
            if ($count === -2) {
                continue;
            }
            $hits[$file][$line] = max(isset($hits[$file][$line]) ? $hits[$file][$line] : 0, $count > 0 ? 1 : 0);
        }
    }
}

$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
$shipped = [];
foreach ($files as $file) {
    $path = str_replace(DIRECTORY_SEPARATOR, '/', $file->getPathname());
    if (substr($path, -4) === '.php' && strpos($path, $root.'/tests/') !== 0) {
        $shipped[] = $path;
    }
}
sort($shipped);

$total = [0, 0];
foreach ($shipped as $path) {
    $name = substr($path, strlen($root) + 1);
    if (! isset($hits[$path])) {
        printf("%-44s not loaded by any test\n", $name);

        continue;
    }
    ksort($hits[$path]);
    $missed = array_keys($hits[$path], 0, true);
    $lines = count($hits[$path]);
    $total[0] += $lines - count($missed);
    $total[1] += $lines;
    $ranges = [];
    foreach ($missed as $line) {
        $last = count($ranges) - 1;
        if ($last >= 0 && $ranges[$last][1] === $line - 1) {
            $ranges[$last][1] = $line;
        } else {
            $ranges[] = [$line, $line];
        }
    }
    printf("%-44s %5.1f%% (%d of %d)%s\n", $name, 100 * ($lines - count($missed)) / max(1, $lines), $lines - count($missed), $lines, $missed === [] ? '' : '  missed: '.implode(' ', array_map(static function ($r) {
        return $r[0] === $r[1] ? (string) $r[0] : $r[0].'-'.$r[1];
    }, $ranges)));
}
printf("Loaded files: %.1f%% (%d of %d lines)\n", 100 * $total[0] / max(1, $total[1]), $total[0], $total[1]);
