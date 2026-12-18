<?php

require __DIR__.'/Bootstrap.php';

try {
    if (getenv('S5_MARIADB_OPT_IN') !== '1') {
        throw new RuntimeException('Set S5_MARIADB_OPT_IN=1 to run this suite.');
    }
    chdir(dirname(__DIR__, 3));
    $groups = ['workflow' => 'Workflow.php', 'activities' => 'Activities.php', 'materials' => 'Materials.php', 'workforce' => 'Workforce.php', 'aggregate' => 'Aggregate.php', 'derivatives' => 'Derivatives.php'];
    $mode = $argv[1] ?? 'all';
    if ($mode === 'all') {
        $failed = false;
        foreach (array_keys($groups) as $group) {
            $child = proc_open([...workerPhp(), __FILE__, $group], [STDIN, STDOUT, STDERR], $pipes, options: ['bypass_shell' => true]);
            $failed = (! is_resource($child) || proc_close($child) !== 0) || $failed;
        }
        exit($failed ? 1 : 0);
    }
    require __DIR__.'/Coordination.php';
    if ($mode === 'worker') {
        $prefix = $argv[2] ?? '';
        $side = $argv[3] ?? '';
        if (! preg_match('/^[a-z0-9_-]+-[a-f0-9]{6}$/D', basename($prefix)) || ! in_array($side, ['A', 'B', 'S'], true)) {
            throw new RuntimeException('Invalid worker arguments.');
        }
        [$app, $db, $server] = bootstrapMariaDb(dirname($prefix));
        runWorker($app, $db, $server, $prefix, $side);
        exit(0);
    }
    if (! isset($groups[$mode])) {
        throw new RuntimeException('Unknown scenario group.');
    }
    $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'s5-mariadb-'.bin2hex(random_bytes(12));
    if (! mkdir($dir, 0700)) {
        throw new RuntimeException('Cannot create a temporary worker directory.');
    }
    [$app, $db, $server] = bootstrapMariaDb($dir);
    echo "START $mode {$server->db} {$server->version} migrations=50", PHP_EOL;
    require __DIR__.'/Fixtures.php';
    require __DIR__.'/Scenarios/'.$groups[$mode];
    $expectedCases = ['workflow' => 36, 'activities' => 9, 'materials' => 13, 'workforce' => 8, 'aggregate' => 13, 'derivatives' => 24];
    check(count(array_unique($verifiedCases)) === $expectedCases[$mode] && count($verifiedCases) === $expectedCases[$mode],
        'Unexpected number of distinct verified scenarios.');
    echo "PASS group $mode verified_cases=".count($verifiedCases).' assertions='.$assertions.PHP_EOL;
} catch (Throwable $error) {
    // Only messages created by the suite are safe for standard output.
    $message = get_class($error) === RuntimeException::class ? $error->getMessage() : get_class($error);
    fwrite(STDERR, 'FAIL '.($mode ?? 'bootstrap').' '.($currentCase ?? '').' '.$message.PHP_EOL);
    exit(1);
}
