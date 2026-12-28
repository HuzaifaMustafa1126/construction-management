<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Daily Site Report {{ $report['id'] }}</title>
    <style>
        @page { size: A4 portrait; margin: 15mm 15mm 21mm; }
        * { box-sizing: border-box; }
        body { margin: 0; font-family: "DejaVu Sans", sans-serif; font-size: 10pt; color: #283b48; line-height: 1.3; }
        h1, h2, h3, p { margin: 0; }
        h1 { font-size: 20pt; line-height: 1.2; color: #18344A; margin-bottom: 3mm; }
        h2 { font-size: 13pt; color: #18344A; border-bottom: 0.7pt solid #ccd3d9; padding-bottom: 1.5mm; margin: 3.5mm 0 2mm; page-break-after: avoid; }
        h3 { font-size: 10.5pt; color: #18344A; margin: 1.5mm 0 0.5mm; page-break-after: avoid; }
        .wrap, th, td { word-wrap: break-word; overflow-wrap: break-word; }
        .company { font-size: 14pt; font-weight: bold; line-height: 1.3; color: #18344A; }
        .company-contact { font-size: 9pt; color: #465762; white-space: pre-wrap; }
        .brand { border-bottom: 2pt solid #18344A; padding-bottom: 2mm; margin-bottom: 3mm; }
        .report-title { font-size: 12pt; font-weight: bold; margin-bottom: 2mm; }
        .meta { font-size: 9pt; color: #465762; margin-bottom: 3mm; }
        .label { color: #465762; font-size: 9pt; font-weight: bold; }
        .field { margin-bottom: 1mm; }
        .narrative { white-space: pre-wrap; margin: 0.5mm 0 1mm; }
        .record { margin: 0 0 2mm; white-space: pre-wrap; }
        table { width: 100%; border-collapse: collapse; table-layout: fixed; margin: 0 0 3mm; font-size: 9pt; }
        thead { display: table-header-group; }
        th { background: #edf0f2; color: #18344A; text-align: left; font-weight: bold; }
        td, th { border: 0.6pt solid #cbd2d8; vertical-align: top; padding: 1.4mm 1.6mm; white-space: pre-wrap; }
        th { white-space: normal; }
        td.number, th.number { text-align: right; }
        .total { font-weight: bold; padding-bottom: 1mm; }
        .continuation { margin: 3mm 0; }
        .empty { color: #465762; font-style: italic; margin: 1mm 0 3mm; }
        .photo-grid { margin: 2mm 0; page-break-inside: avoid; }
        .photo-grid td { width: 50%; padding: 2mm; border: 0; white-space: normal; }
        .photo-image { text-align: center; margin-bottom: 1.5mm; }
        .photo-caption { white-space: pre-wrap; word-wrap: break-word; font-size: 9pt; margin-top: 1mm; }
        .photo-unavailable { border: 0.7pt solid #cbd2d8; color: #465762; padding: 8mm 2mm; text-align: center; }
        .footer { position: fixed; bottom: -13mm; left: 0; right: 0; height: 8mm; border-top: 0.7pt solid #ccd3d9; padding-top: 1.5mm; font-size: 8pt; color: #465762; }
    </style>
</head>
<body>
    @php
        $missing = 'Not recorded';
        $display = static fn ($value) => $value === null || $value === '' ? $missing : $value;
        $contact = array_filter(array_intersect_key($company, array_flip(['address', 'city', 'state', 'postal_code', 'country'])), fn ($value) => $value !== null && $value !== '');
        $channels = array_filter(array_intersect_key($company, array_flip(['phone', 'email', 'website'])), fn ($value) => $value !== null && $value !== '');
        $manyLines = static fn ($value) => preg_match_all('/(?:\\r\\n|\\r|\\n)/', (string) $value) > 3;
        $showHours = array_key_exists('total_man_hours', $report);
    @endphp

    <div class="footer">Daily Site Report &nbsp;|&nbsp; Report {{ $report['id'] }}</div>
    <div class="brand wrap">
        <div class="company">{{ $company['name'] }}</div>
        @if($contact)
            <div class="company-contact">{{ implode(', ', $contact) }}</div>
        @endif
        @if($channels)
            <div class="company-contact">{{ implode(' | ', $channels) }}</div>
        @endif
    </div>

    <h1>Daily Site Report</h1>
    <div class="report-title wrap">{{ $report['title'] }}</div>
    <div class="meta wrap">Report {{ $report['id'] }} &nbsp;|&nbsp; {{ $display($report['report_date']) }} &nbsp;|&nbsp; {{ ucfirst($report['status']) }}</div>

    <h2>Project information</h2>
    <div class="field wrap"><span class="label">Project</span> &nbsp; {{ $project['name'] }}</div>
    <div class="field wrap"><span class="label">Project code</span> &nbsp; {{ $display($project['code']) }}</div>

    @foreach($presentation['section_layout'] ?? \App\Services\DailySiteReportPdfData::DEFAULT_SECTION_LAYOUT as $section)
        @switch($section)
            @case('site_conditions')
    <h2>Site conditions</h2>
    <div class="field wrap"><span class="label">Weather</span> &nbsp; {{ $display($report['weather_conditions']) }}</div>
    <div class="field wrap"><span class="label">Temperature</span> &nbsp; {{ $report['temperature'] !== null && $report['temperature'] !== '' ? $report['temperature'].' °C' : $missing }}</div>
                @break
            @case('reported_progress')
    @if($report['progress_percentage'] !== null)
        <div class="field"><span class="label">Report progress</span> &nbsp; {{ $report['progress_percentage'] }}%</div>
    @endif
                @break
            @case('work_summary')
    <h2>Work summary</h2>
    <h3>Work completed</h3>
    <p class="narrative wrap">{{ $display($report['work_completed']) }}</p>
    <h3>Work in progress</h3>
    <p class="narrative wrap">{{ $display($report['work_in_progress']) }}</p>
                @break
            @case('work_activities')
    @isset($activities)
        <h2>Work activities</h2>
        @if(count($activities))
            @php
                $hasPhase = collect($activities)->contains(fn ($row) => array_key_exists('phase_name_snapshot', $row));
                $hasTask = collect($activities)->contains(fn ($row) => array_key_exists('task_title_snapshot', $row));
                // Dompdf cannot split a table row across pages. Move long authorized
                // descriptions/references into flowing, numbered continuation blocks.
                $continuations = [];
                foreach ($activities as $index => $activity) {
                    $description = $activity['description'] ?? '';
                    if (mb_strlen($description) > 160 || $manyLines($description)
                        || mb_strlen($activity['phase_name_snapshot'] ?? '') > 100
                        || mb_strlen($activity['task_title_snapshot'] ?? '') > 100
                        || $manyLines($activity['phase_name_snapshot'] ?? null) || $manyLines($activity['task_title_snapshot'] ?? null)
                        || $manyLines($activity['unit'])) {
                        $continuations[$index] = $activity;
                    }
                }
            @endphp
            <table>
                <thead>
                    <tr>
                        <th style="width: 7%">No.</th>
                        <th>Activity description</th>
                        @if($hasPhase)<th style="width: 16%">Phase</th>@endif
                        @if($hasTask)<th style="width: 16%">Task</th>@endif
                        <th style="width: 15%" class="number">Quantity</th>
                        <th style="width: 11%">Unit</th>
                        <th style="width: 13%" class="number">Progress</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($activities as $index => $activity)
                        <tr>
                            <td>{{ $loop->iteration }}</td>
                            <td>@if(isset($continuations[$index])) See activity {{ $loop->iteration }} details @else {{ $display($activity['description']) }} @endif</td>
                            @if($hasPhase)<td>@if(!isset($continuations[$index])){{ $display($activity['phase_name_snapshot'] ?? null) }}@endif</td>@endif
                            @if($hasTask)<td>@if(!isset($continuations[$index])){{ $display($activity['task_title_snapshot'] ?? null) }}@endif</td>@endif
                            <td class="number">{{ $display($activity['quantity']) }}</td>
                            <td>@if(!isset($continuations[$index])){{ $display($activity['unit']) }}@endif</td>
                            <td class="number">{{ $display($activity['progress_percentage']) }}@if($activity['progress_percentage'] !== null)%@endif</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
            @foreach($continuations as $index => $activity)
                <div class="continuation wrap">
                    <h3>Activity {{ $index + 1 }} details</h3>
                    @if(array_key_exists('phase_name_snapshot', $activity))
                        <p class="record"><span class="label">Phase</span> {{ $display($activity['phase_name_snapshot']) }}</p>
                    @endif
                    @if(array_key_exists('task_title_snapshot', $activity))
                        <p class="record"><span class="label">Task</span> {{ $display($activity['task_title_snapshot']) }}</p>
                    @endif
                    <p class="record"><span class="label">Unit</span> {{ $display($activity['unit']) }}</p>
                    <p class="narrative">{{ $display($activity['description']) }}</p>
                </div>
            @endforeach
        @else
            <p class="empty">No activities recorded.</p>
        @endif
    @endisset
                @break
            @case('workforce')
    <h2>Workforce</h2>
    @if(count($workers))
        <table>
            <thead>
                <tr>
                    <th>Trade</th>
                    <th class="number" style="width: 20%">Workers</th>
                    @if($showHours)
                        <th class="number" style="width: 24%">Average hours per worker</th>
                        <th class="number" style="width: 20%">Man-hours</th>
                    @endif
                </tr>
            </thead>
            <tbody>
                @foreach($workers as $worker)
                    <tr>
                        <td>{{ $worker['worker_type'] }}</td>
                        <td class="number">{{ $display($worker['workers_present']) }}</td>
                        @if($showHours)
                            <td class="number">{{ $display($worker['hours'] ?? null) }}</td>
                            <td class="number">{{ $display($worker['man_hours'] ?? null) }}</td>
                        @endif
                    </tr>
                @endforeach
            </tbody>
        </table>
    @else
        <p class="empty">No workforce records.</p>
    @endif
    <p class="total">Total workers: {{ $display($report['total_workers_present']) }}</p>
    @if($showHours)
        <p class="total">Total man-hours: {{ $display($report['total_man_hours']) }}</p>
    @endif
                @break
            @case('materials')
    @isset($materials)
        <h2>Material usage</h2>
        @if(count($materials))
            @php
                // Bounded names and notes can still contain enough explicit line breaks
                // to exceed one page. Keep those rows short and flow their text below.
                $materialContinuations = [];
                foreach ($materials as $index => $material) {
                    if ($manyLines($material['material_name_snapshot']) || $manyLines($material['unit_snapshot'])
                        || $manyLines($material['notes'])) {
                        $materialContinuations[$index] = $material;
                    }
                }
            @endphp
            <table>
                <thead>
                    <tr>
                        <th style="width: 34%">Historical material</th>
                        <th style="width: 17%" class="number">Quantity</th>
                        <th style="width: 15%">Unit</th>
                        <th>Notes</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($materials as $index => $material)
                        <tr>
                            <td>@if(isset($materialContinuations[$index])) See material {{ $loop->iteration }} details @else {{ $material['material_name_snapshot'] }} @endif</td>
                            <td class="number">{{ $display($material['quantity']) }}</td>
                            <td>@if(!isset($materialContinuations[$index])){{ $display($material['unit_snapshot']) }}@endif</td>
                            <td>@if(!isset($materialContinuations[$index])){{ $display($material['notes']) }}@endif</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
            @foreach($materialContinuations as $index => $material)
                <div class="continuation wrap">
                    <h3>Material {{ $index + 1 }} details</h3>
                    <p class="narrative">{{ $material['material_name_snapshot'] }}</p>
                    <p class="narrative"><span class="label">Unit</span> {{ $display($material['unit_snapshot']) }}</p>
                    <p class="narrative"><span class="label">Notes</span> {{ $display($material['notes']) }}</p>
                </div>
            @endforeach
        @else
            <p class="empty">No materials recorded.</p>
        @endif
    @endisset
                @break
            @case('review_information')
    @php
        $approvalFields = ['creator_name' => 'Prepared by', 'submitter_name' => 'Submitted by', 'submitted_at' => 'Submitted at', 'reviewer_name' => 'Reviewed by', 'reviewed_at' => 'Reviewed at', 'review_notes' => 'Review notes'];
        $approval = array_intersect_key($approvalFields, $report);
    @endphp
    @if($approval)
        <h2>Submission and approval</h2>
        @foreach($approval as $field => $label)
            @if(mb_strlen((string) $report[$field]) > 160 || str_contains((string) $report[$field], "\n"))
                <h3>{{ $label }}</h3>
                <p class="narrative wrap">{{ $display($report[$field]) }}</p>
            @else
                <div class="field wrap"><span class="label">{{ $label }}</span> &nbsp; {{ $display($report[$field]) }}</div>
            @endif
        @endforeach
    @endif
                @break
            @case('site_photographs')
    @if(!empty($photos))
        <h2>Site Photographs</h2>
        @foreach(array_chunk($photos, 2, true) as $pair)
            <table class="photo-grid">
                <tbody>
                    <tr>
                        @foreach($pair as $index => $photo)
                            <td>
                                @if($photo['available'])
                                    @php
                                        // Fit the verified dimensions within a printable card without cropping.
                                        $scale = min(82 / $photo['width'], 90 / $photo['height']);
                                    @endphp
                                    <div class="photo-image"><img src="{{ $photo['path'] }}" style="width: {{ $photo['width'] * $scale }}mm; height: {{ $photo['height'] * $scale }}mm;" alt="Photograph"></div>
                                @else
                                    <div class="photo-unavailable">Photograph unavailable</div>
                                @endif
                                <div class="label">Photograph {{ $index + 1 }} @if($photo['photo_date']) &nbsp;|&nbsp; {{ $photo['photo_date'] }} @endif</div>
                                @if($manyLines($photo['caption']))
                                    <p class="photo-caption">Caption continues below.</p>
                                @elseif($photo['caption'] !== null && $photo['caption'] !== '')
                                    <p class="photo-caption">{{ $photo['caption'] }}</p>
                                @endif
                            </td>
                        @endforeach
                        @if(count($pair) === 1)<td></td>@endif
                    </tr>
                </tbody>
            </table>
            @foreach($pair as $index => $photo)
                @if($manyLines($photo['caption']))
                    <h3>Photograph {{ $index + 1 }} caption</h3>
                    <p class="narrative wrap">{{ $photo['caption'] }}</p>
                @endif
            @endforeach
        @endforeach
    @endif
                @break
            @case('observations')
            @case('issues_and_delays')
            @case('safety_notes')
            @case('visitor_notes')
            @case('general_notes')
    @php
        $observationFields = ['issues' => 'Issues', 'delays' => 'Delays', 'delay_reason' => 'Delay reason', 'general_notes' => 'General notes', 'safety_notes' => 'Safety notes', 'visitor_notes' => 'Visitor notes'];
        $observationFields = match ($section) {
            'issues_and_delays' => array_intersect_key($observationFields, array_flip(['issues', 'delays', 'delay_reason'])),
            'safety_notes', 'visitor_notes', 'general_notes' => [$section => $observationFields[$section]],
            default => $observationFields,
        };
        $observations = array_intersect_key($observationFields, $report);
    @endphp
    @if($observations)
        @if($section === 'observations')<h2>Observations</h2>@endif
        @foreach($observations as $field => $label)
            @if(mb_strlen((string) $report[$field]) > 160 || str_contains((string) $report[$field], "\n"))
                <h3>{{ $label }}</h3>
                <p class="narrative wrap">{{ $display($report[$field]) }}</p>
            @else
                <div class="field wrap"><span class="label">{{ $label }}</span> &nbsp; {{ $display($report[$field]) }}</div>
            @endif
        @endforeach
    @endif
                @break
        @endswitch
    @endforeach
</body>
</html>
