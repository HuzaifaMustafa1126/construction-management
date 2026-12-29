<!DOCTYPE html>
<html lang="en">
@php
    $settings = $presentation['settings'] ?? config('document_templates.daily_site_report.defaults');
    $header = $settings['header'];
    $footer = $settings['footer'];
    $format = $settings['formatting'];
    $pictures = $settings['photographs'];
    $primary = $settings['branding']['primary_color'];
    $accent = $settings['branding']['accent_color'];
    // Registry colors are six-digit hex. Choose the higher contrast ink on solid fills.
    $ink = static function ($color) {
        $rgb = array_map(static function ($channel) {
            $v = hexdec($channel) / 255;
            return $v <= 0.04045 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4;
        }, str_split(substr($color, 1), 2));
        return 0.2126 * $rgb[0] + 0.7152 * $rgb[1] + 0.0722 * $rgb[2] > 0.179 ? '#000000' : '#FFFFFF';
    };
    $titleColor = $ink($primary) === '#FFFFFF' ? $primary : '#18344A';
    $footerText = $footer['text'] !== null && $footer['text'] !== '' ? $footer['text'] : $company['name'];
    $compact = $format['spacing'] === 'compact';
    $panel = $format['header_style'] === 'panel';
    $number = ($header['report_number'] === 'compact' ? '#' : 'Report ').$report['id'];
    $date = $report['report_date'];
    if ($date && $header['report_date'] === 'long') {
        $date = (new DateTimeImmutable($date))->format('j F Y');
    }
    $missing = 'Not recorded';
    $display = static fn ($value) => $value === null || $value === '' ? $missing : $value;
    $contact = array_filter(array_intersect_key($company, array_flip(['address', 'city', 'state', 'postal_code', 'country'])), fn ($value) => $value !== null && $value !== '');
    $channels = array_filter(array_intersect_key($company, array_flip(['phone', 'email', 'website'])), fn ($value) => $value !== null && $value !== '');
    // Keep long contact lists in the flow instead of overrunning the fixed footer.
    $showContacts = $footer['show_company_contacts'] && $channels;
    $contactText = implode(' | ', $channels);
    $flowContacts = $showContacts && mb_strlen($contactText) + mb_strlen($footerText) > 175;
    $manyLines = static fn ($value) => preg_match_all('/\R/u', (string) $value) > 3;
    $showHours = array_key_exists('total_man_hours', $report);
    $layout = $presentation['section_layout'] ?? ['site_conditions', 'reported_progress', 'work_summary',
        ...array_slice(config('document_templates.daily_site_report.section_order'), 2)];
@endphp
<head>
    <meta charset="UTF-8">
    <title>{{ $header['heading'] }} {{ $report['id'] }}</title>
    <style>
        @page { size: A4 portrait; margin: 21mm 15mm 29mm; }
        body { margin: 0; font-family: "DejaVu Sans", sans-serif; font-size: 9.5pt; color: #243948; line-height: 1.32; word-wrap: break-word; }
        h1, h2, h3, p { margin: 0; }
        .running { position: fixed; top: -13mm; left: 0; right: 0; font-size: 8pt; font-weight: bold; color: {{ $titleColor }}; border-bottom: 1pt solid {{ $primary }}; padding-bottom: 2mm; }
        .right { float: right; font-weight: normal; }
        .footer { position: fixed; bottom: -25mm; height: 20mm; left: 0; right: 0; border-top: 1pt solid {{ $accent }}; padding-top: 2mm; font-size: 8pt; color: #43596A; }
        .footer-copy { width: 80%; word-wrap: break-word; }
        .together { page-break-inside: avoid; }
        .brand { border-left: 4pt solid {{ $accent }}; padding: 3mm 4mm; background: {{ $panel ? $primary : '#F0F4F7' }}; color: {{ $panel ? $ink($primary) : $titleColor }}; }
        .brand-logo { float: right; margin-left: 3mm; padding: 1mm; background: #FFFFFF; line-height: 1; }
        .company { font-size: 10pt; font-weight: bold; letter-spacing: .4pt; }
        h1 { font-size: 20pt; line-height: 1.16; margin-top: 1mm; }
        .subtitle { font-size: 9pt; margin-top: 1mm; }
        .report-title { font-size: 13pt; font-weight: bold; color: {{ $titleColor }}; margin: 3mm 0 1mm; }
        .meta { font-size: 9pt; color: #425969; }
        .project { margin-top: 2mm; padding: 2mm 3mm; border: .65pt solid #CDD9E1; }
        h2 { font-size: 11pt; color: {{ $titleColor }}; margin: {{ $compact ? 2 : 4 }}mm 0 1.5mm; page-break-after: avoid; }
        @if($format['section_heading'] === 'professional')
        h2 { padding: 1mm 2mm; border-left: 2.5pt solid {{ $accent }}; background: #EFF4F7; }
        @endif
        h3 { font-size: 9.5pt; color: {{ $titleColor }}; margin: 1.5mm 0 .5mm; page-break-after: avoid; }
        .wrap, th, td { word-wrap: break-word; overflow-wrap: break-word; }
        .label { color: #425969; font-size: 8.5pt; font-weight: bold; }
        .field { margin-bottom: .8mm; }
        .narrative, .record { white-space: pre-wrap; margin: .5mm 0 1mm; }
        table { width: 100%; border-collapse: collapse; table-layout: fixed; margin: 0 0 2mm; font-size: 8.5pt; }
        thead { display: table-header-group; }
        td, th { border-bottom: .5pt solid #CFDBE2; vertical-align: top; padding: {{ $compact ? 0.8 : 1.4 }}mm 1.4mm; white-space: pre-wrap; }
        th { white-space: normal; background: {{ $primary }}; color: {{ $ink($primary) }}; font-size: 8pt; text-align: left; font-weight: bold; }
        tr:nth-child(even) td { background: #F5F8FA; }
        td.number, th.number { text-align: right; }
        .continuation { margin: 2mm 0; }
        .empty { color: #465762; font-style: italic; margin: 1mm 0 2mm; }
        .cards { margin: 3mm 0 0; }
        .cards td { background: #F0F4F7; border-right: 2pt solid white; padding: 2mm 3mm; }
        .value { color: {{ $titleColor }}; font-size: 11pt; font-weight: bold; }
        .track { background: #DEE7ED; height: 4pt; margin-top: 1.5mm; }
        .fill { background: {{ $accent }}; height: 4pt; }
        .photo-grid { margin: 1mm 0; page-break-inside: avoid; }
        .photo-grid td { width: {{ $pictures['columns'] === 1 ? 100 : 50 }}%; padding: 2mm; border: .6pt solid #D6E0E7; white-space: normal; }
        .photo-image { text-align: center; margin-bottom: 1.5mm; background: #F0F4F7; }
        .photo-caption { white-space: pre-wrap; word-wrap: break-word; font-size: 9pt; margin-top: 1mm; }
        .photo-unavailable { color: #465762; background: #F0F4F7; padding: 8mm 2mm; text-align: center; }
    </style>
</head>
<body>
    <div class="running"><span class="right">{{ $number }} &nbsp; / &nbsp; {{ $display($date) }}</span>{{ isset($sampleAudience) ? "Sample Report \u{2014} Preview Only / ".$sampleAudience : "Daily Site Report" }}</div>
    <div class="footer">
        <div class="footer-copy">
            <strong>{{ $footerText }}</strong>
            @if($showContacts && ! $flowContacts)
                <div>{{ $contactText }}</div>
            @endif
        </div>
    </div>
    <div class="brand wrap">
        @if($header['show_logo'] && !empty($logo))
            <div class="brand-logo"><img src="{{ $logo['path'] }}" style="width: {{ $logo['width'] }}mm; height: {{ $logo['height'] }}mm" alt=""></div>
        @endif
        <div class="company">{{ $company['name'] }}</div>
        <h1>{{ $header['heading'] }}</h1>
        @if($header['subtitle'] !== null && $header['subtitle'] !== '')<div class="subtitle">{{ $header['subtitle'] }}</div>@endif
        @if($header['show_company_information'] && $contact)
            <div class="subtitle">{{ implode(', ', $contact) }}</div>
        @endif
    </div>

    <div class="report-title wrap">{{ $report['title'] }}</div>
    <div class="meta wrap"><span class="label">Report status</span> &nbsp; {{ ucfirst($report['status']) }}</div>
    <div class="project wrap">
        <div class="label">Project information</div>
        <strong>{{ $project['name'] }}</strong> &nbsp; / &nbsp; {{ $display($project['code']) }}
    </div>

    @foreach($layout as $section)
        @switch($section)
            @case('site_conditions')
                <table class="cards">
                    <tr>
                        <td><div class="label">Weather</div><div class="value">{{ $display($report['weather_conditions']) }}</div></td>
                        <td><div class="label">Temperature</div><div class="value">{{ $display($report['temperature']) }}@if($display($report['temperature']) !== $missing) &deg;C @endif</div></td>
                    </tr>
                </table>
                @break
            @case('reported_progress')
                @if($report['progress_percentage'] !== null)
                    <div class="field"><span class="label">Report progress</span> &nbsp; <strong>{{ $report['progress_percentage'] }}%</strong></div>
                    @if($format['progress'] === 'bar')
                        <div class="track">@if($report['progress_percentage'] > 0)<div class="fill" style="width: {{ min(100, (float) $report['progress_percentage']) }}%"></div>@endif</div>
                    @endif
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
                <table class="cards" style="margin-top: 0">
                    <tr>
                        <td><div class="label">Total workers: </div><div class="value">{{ $display($report['total_workers_present']) }}</div></td>
                        @if($showHours)<td><div class="label">Total man-hours: </div><div class="value">{{ $display($report['total_man_hours']) }}</div></td>@endif
                    </tr>
                </table>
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
                    $reviewText = implode('', array_intersect_key($report, $approval));
                    $keepReview = mb_strlen($reviewText) < 500 && ! $manyLines($reviewText);
                @endphp
                @if($approval)
                    <div class="{{ $keepReview ? 'together' : '' }}">
                        <h2>Submission and approval</h2>
                        @foreach($approval as $field => $label)
                            @php
                                $value = $report[$field];
                                if ($value && in_array($field, ['submitted_at', 'reviewed_at'], true)) {
                                    $value = (new DateTimeImmutable($value))->format('j M Y, H:i T');
                                }
                            @endphp
                            @if(mb_strlen((string) $report[$field]) > 160 || str_contains((string) $report[$field], "\n"))
                                <h3>{{ $label }}</h3>
                                <p class="narrative wrap">{{ $display($value) }}</p>
                            @else
                                <div class="field wrap"><span class="label">{{ $label }}</span> &nbsp; {{ $display($value) }}</div>
                            @endif
                        @endforeach
                    </div>
                @endif
                @break
            @case('site_photographs')
                @if(!empty($photos))
                    <h2>Site Photographs</h2>
                    @foreach(array_chunk($photos, $pictures['columns'], true) as $pair)
                        <table class="photo-grid">
                            <tbody>
                                <tr>
                                    @foreach($pair as $index => $photo)
                                        <td>
                                            @if($photo['available'])
                                                @php
                                                    // Fit the verified dimensions within a printable card without cropping.
                                                    $scale = min(($pictures['columns'] === 1 ? 166 : 82) / $photo['width'], ($pictures['columns'] === 1 ? 110 : 75) / $photo['height']);
                                                @endphp
                                                <div class="photo-image"><img src="{{ $photo['path'] }}" style="width: {{ $photo['width'] * $scale }}mm; height: {{ $photo['height'] * $scale }}mm;" alt="Photograph"></div>
                                            @else
                                                <div class="photo-unavailable">Photograph unavailable</div>
                                            @endif
                                            <div class="label">Photograph {{ $index + 1 }} @if($photo['photo_date']) &nbsp;|&nbsp; {{ $photo['photo_date'] }} @endif</div>
                                            @if($pictures['show_captions'] && $manyLines($photo['caption']))
                                                <p class="photo-caption">Caption continues below.</p>
                                            @elseif($pictures['show_captions'] && $photo['caption'] !== null && $photo['caption'] !== '')
                                                <p class="photo-caption">{{ $photo['caption'] }}</p>
                                            @endif
                                        </td>
                                    @endforeach
                                    @if(count($pair) < $pictures['columns'])<td></td>@endif
                                </tr>
                            </tbody>
                        </table>
                        @foreach($pair as $index => $photo)
                            @if($pictures['show_captions'] && $manyLines($photo['caption']))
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
                    <h2>{{ match ($section) {
                        'issues_and_delays' => 'Issues and delays',
                        'safety_notes' => 'Safety notes',
                        'visitor_notes' => 'Visitor notes',
                        'general_notes' => 'General notes',
                        default => 'Observations',
                    } }}</h2>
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
    @if($flowContacts)
        <h3>Company contacts</h3>
        <p class="wrap">{{ $contactText }}</p>
    @endif
</body>
</html>
