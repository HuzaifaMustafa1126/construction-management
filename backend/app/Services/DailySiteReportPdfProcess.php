<?php

namespace App\Services;

/** A single trusted CLI child with no ability to spawn another process. */
class DailySiteReportPdfProcess
{
    public static function available(): bool
    {
        return config('daily_site_report_pdf.enabled') && config('daily_site_report_pdf.runtime_verified')
            && is_file((string) config('daily_site_report_pdf.php_binary'))
            && function_exists('proc_open') && function_exists('proc_terminate');
    }

    public function run(string $workspace, int $deadline, string $manifestDigest): array
    {
        $binary = realpath((string) config('daily_site_report_pdf.php_binary'));
        abort_unless($binary && is_file($binary) && function_exists('proc_open') && function_exists('proc_terminate'), 503, 'PDF renderer is unavailable.');
        $limits = config('daily_site_report_pdf.limits');
        $disabled = trim(ini_get('disable_functions').',exec,shell_exec,system,passthru,proc_open,popen,pcntl_exec', ',');
        $arguments = [$binary, '-d', 'memory_limit='.$limits['memory_bytes'], '-d', 'display_errors=0', '-d', 'log_errors=0',
            '-d', 'disable_functions='.$disabled];
        if (config('daily_site_report_pdf.load_gd')) {
            $arguments = [...$arguments, '-d', 'extension=gd'];
        }
        $arguments = [...$arguments, base_path('bin/daily-site-report-pdf.php'), $workspace, $manifestDigest, (string) $limits['workspace_bytes']];
        $null = DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
        $process = @proc_open($arguments, [0 => ['file', $null, 'r'], 1 => ['pipe', 'w'], 2 => ['file', $null, 'w']], $pipes, base_path(), null, ['bypass_shell' => true]);
        abort_unless(is_resource($process), 503, 'PDF renderer is unavailable.');
        $peak = 0;
        try {
            $status = proc_get_status($process);
            $pid = $status['pid'];
            while ($status['running']) {
                abort_if(hrtime(true) >= $deadline, 503, 'PDF rendering deadline exceeded.');
                $peak = max($peak, DailySiteReportPdfWorkspace::bytes($workspace));
                abort_if($peak > $limits['workspace_bytes'], 422, 'The report exceeds the PDF workspace limit.');
                usleep(20000);
                $status = proc_get_status($process);
            }
            // The trusted child emits one bounded result after writing its artifact.
            $contents = stream_get_contents($pipes[1], 4097);
        } finally {
            // The process resource, rather than an untrusted PID, owns termination.
            if (proc_get_status($process)['running']) {
                proc_terminate($process, 9);
                do {
                    usleep(10000);
                    $running = proc_get_status($process)['running'];
                } while ($running);
            }
            fclose($pipes[1]);
            proc_close($process);
        }
        abort_if(hrtime(true) >= $deadline, 503, 'PDF rendering deadline exceeded.');
        $result = is_string($contents) && strlen($contents) <= 4096 ? json_decode($contents, true) : null;
        abort_unless(is_array($result), 503, 'PDF renderer is unavailable.');
        abort_if(($result['status'] ?? 503) !== 200, ($result['status'] ?? 503) === 422 ? 422 : 503, 'PDF rendering could not finish.');
        abort_unless($status['exitcode'] === 0, 503, 'PDF renderer is unavailable.');

        return $result + ['pid' => $pid, 'workspace_peak_bytes' => max($peak, DailySiteReportPdfWorkspace::bytes($workspace))];
    }
}
