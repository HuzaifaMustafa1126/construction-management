<?php

use App\Models\DailySiteReport;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Spatie\Activitylog\Models\Activity;

$assertions = 0;
$verifiedCases = [];
function ready($p)
{
    clearstatcache(true, $p);

    return is_file($p);
}
function waitFor($fn, $label, $seconds = 32)
{
    $end = microtime(true) + $seconds;
    do {
        if ($v = $fn()) {
            return $v;
        }usleep(20000);
    } while (microtime(true) < $end);
    throw new RuntimeException("Timed out: $label");
}
function check($ok, $label)
{
    global $assertions;
    $assertions++;
    if (! $ok) {
        throw new RuntimeException($label);
    }
}
function runWorker($app, $db, $server, $prefix, $side): void
{
    $job = json_decode(file_get_contents($prefix.$side.'.job'), true);
    $matches = fn ($sql) => str_contains(strtolower($sql), $job['needle']) && (in_array($job['verb'], ['update', 'sql-update'], true) ? str_starts_with(strtolower(ltrim($sql)), 'update ') : str_contains(strtolower($sql), $job['verb']));
    $dateGate = $side !== 'S' && in_array($job['verb'], ['insert into', 'update'], true);
    $db->beforeExecuting(function ($sql) use ($matches, $prefix, $side, $server, $dateGate) {
        if ($matches($sql) && ! ready($prefix.$side.'.before')) {
            file_put_contents($prefix.$side.'.before', (string) $server->cid);
            if ($dateGate) {
                waitFor(fn () => ready($prefix.'.allow'.$side), 'both requests validated before any write');
                file_put_contents($prefix.$side.'.executing', '1');
            }
        }
    });
    if ($side === 'A') {
        $db->listen(function ($event) use ($matches, $prefix) {
            if ($matches($event->sql) && ! ready($prefix.'A.held')) {
                file_put_contents($prefix.'A.held', '1');
                waitFor(fn () => ready($prefix.'.release'), 'worker release', 75);
            }
        });
    }
    if (($job['fault'] ?? null) === true) {
        DailySiteReport::creating(function ($report) {
            $report->project_id = 99999999;
        });
    }
    $auditEvent = match ($job['fault'] ?? null) {
        'audit' => 'site_report.updated',
        'photo-resubmission-audit' => 'site_photo.resubmitted',
        default => null,
    };
    $auditFaultId = null;
    if ($auditEvent !== null) {
        Activity::created(function (Activity $event) use ($auditEvent, &$auditFaultId) {
            if ($event->event === $auditEvent) {
                $auditFaultId = $event->getKey();

                throw new RuntimeException('Injected activity audit failure.');
            }
        });
    }
    if (isset($job['derivative_operation'])) {
        require_once __DIR__.'/DerivativeWorker.php';
        runDerivativeWorker($app, $db, $server, $prefix, $side, $job);

        return;
    }
    $req = Request::create($job['url'], $job['method'], [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.$job['token'],
    ], json_encode((object) $job['payload']));
    $kernel = $app->make(Kernel::class);
    if ($job['verb'] === 'sql-update' && $side === 'A') {
        $db->beginTransaction();
        if ($job['needle'] === 'measurement_units') {
            $db->table('measurement_units')->where('id', basename($job['url']))->lockForUpdate()->sole();
        }
    }
    $response = $kernel->handle($req);
    if ($job['verb'] === 'sql-update' && $side === 'A') {
        if ($response->isSuccessful()) {
            $db->commit();
        } else {
            $db->rollBack();
        }
    }
    $body = json_decode($response->getContent(), true) ?? [];
    $safe = array_intersect_key($body, array_flip(['message', 'errors', 'data']));
    if ($response->getStatusCode() >= 500) {
        $safe = ['message' => 'Server error'];
    }
    $resultPath = $prefix.$side.'.result';
    $result = ['status' => $response->getStatusCode(), 'body' => $safe, 'cid' => $server->cid];
    if (($job['fault'] ?? null) === 'photo-resubmission-audit') {
        $result['attempted_audit_id'] = $auditFaultId;
    }
    file_put_contents($resultPath.'.tmp', json_encode($result, JSON_THROW_ON_ERROR));
    rename($resultPath.'.tmp', $resultPath);
    $kernel->terminate($req, $response);
}

function runPair($name, $a, $b = null, ?Closure $whileWaiting = null)
{
    global $dir, $db, $currentCase;
    $currentCase = $name;
    $prefix = $dir.'/'.preg_replace('/[^a-z0-9_-]/i', '_', $name).'-'.bin2hex(random_bytes(3));
    $jobs = $b === null ? ['S' => $a] : ['A' => $a, 'B' => $b];
    $children = [];
    $start = function ($side) use ($prefix, $jobs, &$children) {
        $job = $jobs[$side];
        if ($side === 'B' && isset($job['alternate_token'])) {
            $job['token'] = $job['alternate_token'];
        } unset($job['alternate_token']);
        file_put_contents($prefix.$side.'.job', json_encode($job));
        $children[$side] = proc_open([...workerPhp(), __DIR__.'/run.php', 'worker', $prefix, $side], [0 => ['pipe', 'r'], 1 => ['file', $prefix.$side.'.out', 'w'], 2 => ['file', $prefix.$side.'.err', 'w']], $pipes, null, null, ['bypass_shell' => true]);
        check(is_resource($children[$side]), 'Worker process could not be launched.');
        fclose($pipes[0]);
    };
    try {
        if ($b === null) {
            $start('S');
        } elseif ($a['pause_generated'] ?? false) {
            $start('A');
            waitFor(fn () => ready($prefix.'A.generated'), "$name generated before publication");
            $whileWaiting?->__invoke($prefix);
            $start('B');
            waitFor(fn () => ready($prefix.'B.result'), "$name B completed before publication");
            if ($a['interrupt'] ?? false) {
                $pid = proc_get_status($children['A'])['pid'];
                check(proc_terminate($children['A']), 'Terminate owned paused worker.');
                waitFor(fn () => ! proc_get_status($children['A'])['running'], 'Owned worker terminated', 5);
                file_put_contents($prefix.'A.result', json_encode(['status' => 499, 'pid' => $pid,
                    'cid' => (int) file_get_contents($prefix.'A.connection'), 'outputs' => json_decode(file_get_contents($prefix.'A.generated'), true)]));
            } else {
                file_put_contents($prefix.'.release', '1');
                file_put_contents($prefix.'.continue', '1');
            }
        } else {
            $dateGate = in_array($a['verb'], ['insert into', 'update'], true);
            $start('A');
            if ($dateGate) {
                $start('B');
                waitFor(fn () => ready($prefix.'A.before') && ready($prefix.'B.before'), "$name both validated pre-write");
                file_put_contents($prefix.'.allowA', '1');
            }
            waitFor(fn () => ready($prefix.'A.held'), "$name A acquired");
            if ($dateGate) {
                file_put_contents($prefix.'.allowB', '1');
            } else {
                $start('B');
            }
            waitFor(fn () => ready($prefix.'B.before'), "$name B attempted");
            $aid = (int) file_get_contents($prefix.'A.before');
            $bid = (int) file_get_contents($prefix.'B.before');
            check($aid !== $bid, "$name independent IDs");
            if ($dateGate) {
                waitFor(fn () => ready($prefix.'B.executing'), "$name B entered final SQL after validation barrier");
            }
            waitFor(fn () => $db->selectOne('SELECT 1 AS waiting FROM information_schema.INNODB_LOCK_WAITS w JOIN information_schema.INNODB_TRX r ON r.trx_id=w.requesting_trx_id JOIN information_schema.INNODB_TRX b ON b.trx_id=w.blocking_trx_id WHERE r.trx_mysql_thread_id=? AND b.trx_mysql_thread_id=?', [$bid, $aid]), "$name actual InnoDB wait");
            file_put_contents($prefix.'.observed-lock', json_encode(['holder' => $aid, 'waiter' => $bid]));
            $whileWaiting?->__invoke($prefix);
            file_put_contents($prefix.'.release', '1');
        }
        $result = [];
        foreach ($jobs as $side => $job) {
            waitFor(fn () => ready($prefix.$side.'.result'), "$name $side response");
            $result[] = json_decode(file_get_contents($prefix.$side.'.result'), true);
        }
        if ($a['pause_generated'] ?? false) {
            check($result[0]['cid'] !== $result[1]['cid'], "$name independent process connections");
        }

        return $result;
    } finally {
        file_put_contents($prefix.'.continue', '1');
        file_put_contents($prefix.'.allowA', '1');
        file_put_contents($prefix.'.allowB', '1');
        file_put_contents($prefix.'.release', '1');
        foreach ($children as $child) {
            if (is_resource($child)) {
                if (proc_get_status($child)['running']) {
                    usleep(100000);
                    if (proc_get_status($child)['running']) {
                        proc_terminate($child);
                    }
                }proc_close($child);
            }
        }
        foreach (array_keys($jobs) as $side) {
            if (is_file($prefix.$side.'.job')) {
                unlink($prefix.$side.'.job');
            }
        }
    }
}
function expect($result, $statuses, $key = null)
{
    check(array_column($result, 'status') === $statuses, 'unexpected HTTP statuses '.implode('/', array_column($result, 'status')));
    if ($key) {
        check(isset(end($result)['body']['errors'][$key]), "missing error $key");
    }
}
function emit(string $name, array $result, array $events, array $details = []): void
{
    global $verifiedCases;
    if (count($result) !== 2) {
        return;
    }
    $verifiedCases[] = $name;
    echo json_encode([
        'scenario' => $name,
        'connection_ids' => array_column($result, 'cid'),
        'http' => array_column($result, 'status'),
        'events' => $events,
        'lock_wait_verified' => true,
    ] + $details, JSON_THROW_ON_ERROR).PHP_EOL;
}
