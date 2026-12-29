<?php

namespace App\Services;

use App\Models\Company;

final class DailySiteReportSample
{
    public static function data(Company $company, bool $client): array
    {
        // Construct the public projection first. No project or business record is consulted.
        $data = [
            'sampleAudience' => $client ? 'Client' : 'Internal',
            'company' => $company->only(['name']),
            'project' => ['name' => 'Riverside Business Centre', 'code' => 'RBC-042'],
            'report' => [
                'id' => 1042, 'report_date' => '2026-09-16', 'status' => 'approved',
                'title' => 'North wing | Level two structure',
                'weather_conditions' => 'Clear with light winds', 'temperature' => 26,
                'progress_percentage' => 65, 'total_workers_present' => 14,
                'work_completed' => 'Completed the north stair core and checked the slab levels against the approved drawings.',
                'work_in_progress' => 'Fixing steel around the service openings ahead of the next concrete pour.',
            ],
            'workers' => [
                ['worker_type' => 'Carpenters', 'workers_present' => 8],
                ['worker_type' => 'Steel fixers', 'workers_present' => 6],
            ],
        ];
        if ($client) {
            return $data;
        }

        $data['company'] += $company->only(['address', 'city', 'state', 'country', 'postal_code', 'phone', 'email', 'website']);
        $data['report'] += [
            'total_man_hours' => 112, 'issues' => 'Access restricted at east gate.',
            'delays' => 'One hour', 'delay_reason' => 'Delivery bay occupied.',
            'general_notes' => 'Confirm pump booking before the morning shift.',
            'safety_notes' => 'Edge protection checked before work started.',
            'visitor_notes' => 'Structural engineer inspected the slab at 10:30.',
            'creator_name' => 'Jordan Lee', 'submitter_name' => 'Jordan Lee', 'reviewer_name' => 'Alex Morgan',
            'submitted_at' => '2026-09-16T16:00:00Z', 'reviewed_at' => '2026-09-16T17:00:00Z',
            'review_notes' => 'Reinforcement inspection accepted.',
        ];
        foreach ($data['workers'] as &$worker) {
            $worker['hours'] = 8;
            $worker['man_hours'] = $worker['workers_present'] * 8;
        }
        $data['activities'] = [['description' => 'Install slab formwork', 'quantity' => 85, 'unit' => 'sq m', 'progress_percentage' => 90]];
        $data['materials'] = [['material_name_snapshot' => 'Reinforcement steel', 'quantity' => 2.5, 'unit_snapshot' => 't', 'notes' => 'North bay']];

        return $data;
    }

    public static function path(int $index): string
    {
        abort_unless(in_array($index, [0, 1], true), 422);

        return resource_path("report-samples/site-{$index}.jpg");
    }

    public static function images(bool $client): array
    {
        $images = [];
        foreach (['North wing structural frame', 'Slab reinforcement detail'] as $index => $caption) {
            // Only the first approved sample is published to clients.
            if ($client && $index !== 0) {
                continue;
            }
            $path = self::path($index);
            abort_unless(is_file($path) && ! is_link($path) && is_readable($path)
                && filesize($path) <= config('daily_site_report_pdf.limits.original_bytes'), 503, 'Sample photograph unavailable.');
            $images[] = ['sample' => $index, 'photo' => ['caption' => $caption, 'photo_date' => '2026-09-16'],
                'digest' => hash_file('sha256', $path)];
        }

        return $images;
    }
}
