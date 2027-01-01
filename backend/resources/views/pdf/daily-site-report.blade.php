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
    $manyLines = static fn ($value) => preg_match_all('/\R/u', (string) $value) > 3;
    $showHours = array_key_exists('total_man_hours', $report);
    $layout = $presentation['section_layout'] ?? ['site_conditions', 'reported_progress', 'work_summary',
        ...array_slice(config('document_templates.daily_site_report.section_order'), 2)];

    $bar = $format['section_heading'] === 'professional';
    $onPrimary = $ink($primary);
    $onAccent = $ink($accent);
    $accentText = $onAccent === '#FFFFFF' ? $accent : $titleColor;
    $approved = ($report['status'] ?? null) === 'approved';
    $statusText = ucfirst(str_replace('_', ' ', $report['status'] ?? $missing));
    $sample = isset($sampleAudience) ? "Sample Report \u{2014} Preview Only / ".$sampleAudience : '';
    $short = static fn ($value, $limit) => mb_strlen((string) $value) <= $limit && !preg_match('/\R/u', (string) $value);
    $brandLogo = $header['show_logo'] && !empty($logo);
    $headingColor = $bar ? $onPrimary : $titleColor;
    $reviewFields = ['creator_name' => 'Prepared by', 'submitter_name' => 'Submitted by', 'submitted_at' => 'Submitted at', 'reviewer_name' => 'Reviewed by', 'reviewed_at' => 'Reviewed at', 'review_notes' => 'Review notes'];
    $review = array_intersect_key($reviewFields, $report);
    $notes = [
        'issues_and_delays' => ['alert', 'Issues and delays', ['issues' => 'Issues', 'delays' => 'Delays', 'delay_reason' => 'Delay reason']],
        'safety_notes' => ['shield', 'Safety notes', ['safety_notes' => 'Safety notes']],
        'visitor_notes' => ['person', 'Visitor notes', ['visitor_notes' => 'Visitor notes']],
        'general_notes' => ['notes', 'General notes', ['general_notes' => 'General notes']],
    ];
    $conditions = in_array('site_conditions', $layout, true);
    $labor = in_array('workforce', $layout, true);
    $indicators = [];
    $atAGlance = $conditions && $labor && array_keys(array_column($settings['sections'] ?? [], 'visible', 'id')) === config('document_templates.daily_site_report.section_order');
    $longWeather = $conditions && ! $short($report['weather_conditions'], 60);
    if ($conditions) {
        $indicators[] = ['weather', 'Weather', $longWeather ? 'See below' : $display($report['weather_conditions'])];
        $indicators[] = ['temperature', 'Temperature', $display($report['temperature']).($display($report['temperature']) === $missing ? '' : "\u{00B0}C")];
    }
    if ($labor && (! $conditions || $atAGlance)) {
        $indicators[] = ['helmet', 'Workers', $display($report['total_workers_present'])];
        if ($showHours) {
            $indicators[] = ['clock', 'Man-hours', $display($report['total_man_hours'])];
        }
    }
    // Group only adjacent, disclosed observations. A reordered section ends the group.
    $groups = [];
    $blocks = [];
    foreach ($layout as $id) {
        if (isset($notes[$id]) || $id === 'observations') {
            foreach ($id === 'observations' ? $notes : [$id => $notes[$id]] as [$symbol, $label, $fields]) {
                $values = array_intersect_key($fields, $report);
                if ($values) {
                    if (end($blocks) !== 'notes') {
                        $blocks[] = 'notes';
                        $groups[array_key_last($blocks)] = [];
                    }
                    $groups[array_key_last($blocks)][] = [$symbol, $label, $values];
                }
            }
        } else {
            $blocks[] = $id;
        }
    }
    $gap = $compact ? 6 : 12;
    $pad = $compact ? 2.4 : 5.0;
    $wideFooter = mb_strlen($footerText) > 50 || preg_match('/\R/u', $footerText);
    $foot = $wideFooter ? $company['name'] : $footerText;
    $flowContacts = $showContacts && ! $short($contactText, 80);
    $footHeight = $showContacts && ! $flowContacts ? 23 : 16;
    $summary = ['work_completed' => ['check', 'Work completed'], 'work_in_progress' => ['pending', 'Work in progress']];
    $pairedSummary = $short($report['work_completed'], 185) && $short($report['work_in_progress'], 185);
@endphp
<head>
    <meta charset="UTF-8">
    <title>{{ $header['heading'] }} {{ $report['id'] }}</title>
    <style>
        @page { size: A4 portrait; margin: 26mm 8mm {{ $footHeight }}mm; }
        @page :first { margin-top: 5.5mm; }
        body { margin: 0; font-family: "DejaVu Sans", sans-serif; font-size: 9.4pt; line-height: 1.22; color: #1C2B38; word-wrap: break-word; }
        h1,h2,h3,p { margin: 0; }
        table { border-collapse: collapse; table-layout: fixed; width: 100%; font-size: 9pt; word-wrap: break-word; }
        th,td,.wrap { word-wrap: break-word; overflow-wrap: break-word; }
        thead { display: table-header-group; }
        tr,.together { page-break-inside: avoid; }
        h2,h3 { page-break-after: avoid; }
        .label,.fine { font-size: 7.5pt; color: #485D70; }
        .label { font-weight: bold; }
        .mark { display: inline-block; width: 15pt; height: 15pt; vertical-align: middle; margin-right: 6pt; line-height: 1pt; }
        .mast { position: relative; background: {{ $primary }}; color: {{ $onPrimary }}; padding: {{ $compact ? 8 : 12 }}pt 12pt; }
        .mast table { width: 87%; color: {{ $onPrimary }}; }
        .mast td { vertical-align: middle; padding: 0; }
        .identity { width: 31%; font-weight: bold; font-size: 10pt; border-right: .65pt solid {{ $onPrimary }}; }
        .identity img { vertical-align: middle; }
        .mast .headline { padding-left: 12pt; font-weight: bold; font-size: 11pt; }
        h1 { font-size: {{ mb_strlen($header['heading']) > 20 ? 16 : 20 }}pt; line-height: 1.15; margin-bottom: 3pt; }
        .sample { font-size: 8pt; font-weight: normal; margin-top: 3pt; }
        .mast-info { font-size: 8pt; margin-top: 4pt; }
        .running { position: fixed; top: -21.5mm; left: 0; right: 0; padding: 6pt 12pt; background: {{ $primary }}; color: {{ $onPrimary }}; font-size: 7.3pt; min-height: 31pt; }
        .running .reference { margin-left: 27%; }
        .running b { font-size: 12pt; }
        .running .company { float: left; width: 24%; margin-right: 12pt; border-right: .6pt solid {{ $onPrimary }}; font-weight: bold; }
        .footer { position: fixed; bottom: -{{ $footHeight-5 }}mm; height: {{ $footHeight-9 }}mm; left: 0; right: 0; border-top: 1pt solid {{ $accent }}; padding-top: 4pt; font-size: 7pt; color: #43596A; }
        .foot-right { float: right; margin-right: {{ $footer['page_numbering'] === 'none' ? 0 : 54 }}pt; text-align: right; }
        .footer-copy { width: 58%; }
        .project, .metric, .progress, .note, .review, .summary { background: #F1F3F5; border: .65pt solid #CCD6DE; border-radius: 3pt; }
        .project { margin-top: {{ $gap }}pt; padding: 7pt 10pt; }
        .project td { vertical-align: middle; padding: 0; }
        .project .symbol { display: inline-block; width: 27pt; height: 27pt; color: {{ $titleColor }}; }
        .eyebrow, .note-title, h3 { font-weight: bold; color: {{ $accentText }}; font-size: 9.2pt; }
        .eyebrow { font-size: 8.5pt; }
        .project-name { color: {{ $titleColor }}; font-size: 15pt; font-weight: bold; margin: 1pt 0; }
        .status { background: #DFE6EB; color: #253946; padding: 5pt; font-weight: bold; font-size: 9pt; border-radius: 4pt; text-align: center; }
        .status .mark { width: 12pt; height: 12pt; margin-right: 4pt; }
        .approved { color: white; background: #227A37; }
        .metrics { margin-top: {{ $gap }}pt; border-collapse: separate; border-spacing: 0; }
        .metrics td { vertical-align: middle; padding: 0; }
        .metrics .metric { padding: 6pt; vertical-align: top; }
        .metrics .spacer { width: 6pt; }
        .metric .symbol { display: inline-block; width: 21pt; height: 21pt; margin: 0; color: {{ $accentText }}; }
        .metrics .metric-value { vertical-align: top; font-size: 16pt; font-weight: bold; line-height: 1.13; }
        .metric-value .label { font-size: 8.2pt; margin-bottom: 2pt; }
        .progress { margin-top: {{ $gap }}pt; padding: 10pt 10pt; font-weight: bold; font-size: 9.5pt; }
        .track { float: right; width: 63%; background: #CDD6DD; border-radius: 4pt; }
        .fill { background: {{ $accent }}; border-radius: 4pt; text-align: right; color: {{ $onAccent }}; }
        .track,.fill { height: 18pt; }
        .fill { line-height: 1.43; }
        h2 { margin: {{ $gap }}pt 0 2pt; font-size: 11.3pt; padding: 5pt 10pt; color: {{ $headingColor }}; font-weight: bold; border-radius: 2pt; }
        @if($bar)
            h2 { background: {{ $primary }}; }
        @else
            h2 { border-bottom: .9pt solid {{ $primary }}; }
        @endif
        .summary { background: white; padding: 9pt 0; }
        .summary td { padding: 0 10pt; vertical-align: top; }
        .summary .narrative { min-height: {{ $compact ? 22 : 62 }}pt; }
        .summary h3 { margin-bottom: 5pt; }
        h3 { margin: 4pt 0 2pt; }
        .narrative,.record { white-space: pre-wrap; margin: 2pt 0 4pt; }
        .field { padding: 2pt 0; }
        .empty { font-style: italic; color: #475868; }
        .continuation { margin: 4pt 0; }
        .grid td, .grid th { padding: {{ $pad }}pt 6pt; border: .5pt solid #CDD7E0; text-align: left; vertical-align: top; white-space: pre-wrap; }
        .grid th { background: #E3E8EB; font-size: 8.4pt; font-weight: bold; white-space: normal; }
        .grid td.number, .grid th.number { text-align: center; }
        .grid tr:nth-child(even) td { background: #F1F4F6; }
        .grid .totals td { background: #DBE4EA; font-weight: bold; }
        .photo-grid { margin-top: 5pt; page-break-inside: avoid; }
        .photo-grid td { vertical-align: top; padding: 0; width: {{ 100 / $pictures['columns'] }}%; }
        .photo-image { text-align: center; line-height: 0; background: #F0F3F5; }
        .photo-caption { font-size: 9pt; font-weight: bold; white-space: pre-wrap; margin: 4pt 0 3pt; }
        .photo-unavailable { background: #F0F3F5; padding: 8mm; text-align: center; }
        .note-grid { margin-top: 7pt; border-collapse: separate; border-spacing: 0; }
        .note-grid td { vertical-align: top; padding: 0; }
        .note-grid .gutter { width: 7pt; }
        .note-title { background: #E4E9EC; padding: 4.8pt 9pt; }
        .bullet { display: inline-block; width: 3pt; height: 3pt; background: {{ $accent }}; margin-right: 6pt; vertical-align: middle; }
        .note-body { padding: 5pt 10pt; min-height: {{ $compact ? 21 : 45 }}pt; }
        .review { margin-top: {{ $gap+6 }}pt; border-color: #BCD0C0; background: white; }
        .review h2 { background: #E7F3E9; color: #207337; margin: 0; padding: 7pt 11pt; font-size: 16pt; }
        .review td { padding: 3pt 12pt; vertical-align: top; }
        .review .person { font-weight: bold; font-size: 12pt; margin: 3pt 0; }
        .review-note { background: #F1F3F5; padding: 8pt 10pt; margin: 7pt 11pt 12pt; }
        .together { page-break-inside: avoid; }
        .narrative, .continuation, .record { white-space: pre-wrap; margin: 2pt 0; }
        .photo-grid td { white-space: normal; }
        .photo-caption { font-weight: bold; font-size: 9pt; white-space: pre-wrap; margin: 4pt 0; }
        .number { text-align: center; }
    </style>
</head>
<body>
    <div class="running" data-mark="angle" style="border-bottom:0 solid {{ $accent }}">
        <div class="company">
            @if($brandLogo)
                @php
                    $smallScale = min(18 / $logo['width'], 8 / $logo['height']);
                @endphp
                <img src="{{ $logo['path'] }}" style="width:{{ $logo['width'] * $smallScale }}mm;height:{{ $logo['height'] * $smallScale }}mm;background:white;vertical-align:middle" alt="">
            @endif
            {{ \Illuminate\Support\Str::limit($company['name'], $brandLogo ? 10 : 30) }}
        </div>
        <div class="reference">
            <b>{{ \Illuminate\Support\Str::limit($header['heading'], 30) }}</b>
            <div>{{ $number }} &nbsp; | &nbsp; {{ $display($date) }} &nbsp; {{ $sample }}</div>
        </div>
    </div>
    <div class="footer">
        <div class="foot-right">{{ $number }} &nbsp; | &nbsp; {{ $display($date) }} @if($footer['page_numbering'] !== 'none') &nbsp;| @endif</div>
        <div class="footer-copy">
            <strong>{{ \Illuminate\Support\Str::limit($foot, 50) }}</strong>
            @if(mb_strlen($foot) + mb_strlen($header['heading']) < 65 && !$footer['text']) &nbsp; | &nbsp; {{ $header['heading'] }} @endif
            @if($showContacts && ! $flowContacts)<div>{{ $contactText }}</div>@endif
        </div>
    </div>
    <div class="mast" data-mark="angle" style="border-bottom: {{ $panel ? 0 : 1.2 }}pt solid {{ $accent }}">
        <table><tr>
            <td class="identity">
                @if($brandLogo)
                    @php
                        $fit = min(27 / $logo['width'], 12 / $logo['height']);
                    @endphp
                    <div style="background: white; padding: 2pt; width: {{ $logo['width'] * $fit }}mm">
                        <img src="{{ $logo['path'] }}" style="width: {{ $logo['width'] * $fit }}mm; height: {{ $logo['height'] * $fit }}mm" alt="">
                    </div>
                @endif
                @if(!$brandLogo || mb_strlen($company['name']) < 35)
                    {{ $company['name'] }}
                @endif
            </td>
            <td class="headline">
                <h1>{{ $header['heading'] }}</h1>
                {{ $number }} &nbsp; | &nbsp; {{ $display($date) }}
                @if($sample)<div class="sample">{{ $sample }}</div>@endif
            </td>
        </tr></table>
    </div>
    @if($header['subtitle'] || ($header['show_company_information'] && $contact) || ($brandLogo && mb_strlen($company['name']) >= 35))
        <div class="mast-info wrap">
            @if($brandLogo && mb_strlen($company['name']) >= 35)<strong>{{ $company['name'] }}</strong>@endif
            @if($header['subtitle'])<b>{{ $header['subtitle'] }}</b>@endif
            @if($header['show_company_information'] && $contact) {{ implode(', ', $contact) }} @endif
        </div>
    @endif
    <div class="project wrap">
        <table><tr>
            <td style="width: 8%"><span class="symbol" data-mark="building"></span></td>
            <td>
                <div class="eyebrow">Project information</div>
                <div class="project-name">{{ $project['name'] }}</div>
                {{ $display($project['code']) }} &nbsp; | &nbsp; {{ $report['title'] }}
            </td>
            @if(!empty($report['status']))
                <td style="width: 21%"><div class="status {{ $approved ? 'approved' : '' }}">
                    @if($approved)<span class="mark" style="color:white" data-mark="check"></span>@endif{{ $statusText }}
                </div></td>
            @endif
        </tr></table>
    </div>
    @foreach($blocks as $position => $section)
        @if($indicators && ($section === 'site_conditions' || ($section === 'workforce' && ! $conditions)))
            <table class="metrics"><tr>
                @foreach($indicators as [$symbol, $label, $value])
                    @unless($loop->first)<td class="spacer"></td>@endunless
                    <td class="metric" style="width: {{ 96 / count($indicators) }}%">
                        <table><tr>
                            <td style="width: 26pt; height: 41pt"><span class="symbol" data-mark="{{ $symbol }}"></span></td>
                            <td class="metric-value" style="width: 74%">
                                <div class="label">{{ $label }}</div>
                                @if($symbol === 'weather' && mb_strlen($value) > 12 && str_contains($value, ' '))
                                    <div>{{ explode(' ', $value, 2)[0] }}</div>
                                    <div style="font-size: 7.5pt; font-weight: normal; line-height: 1.25">{{ explode(' ', $value, 2)[1] }}</div>
                                @else
                                    <div style="font-size: {{ mb_strlen((string) $value) > 11 ? 9 : 15 }}pt">{{ $value }}</div>
                                @endif
                            </td>
                        </tr></table>
                    </td>
                @endforeach
            </tr></table>
        @endif
        @switch($section)
            @case('site_conditions')
                @if($longWeather)
                    <p class="narrative wrap">{{ $report['weather_conditions'] }}</p>
                @endif
                @break
            @case('reported_progress')
                @if($report['progress_percentage'] !== null)
                    @php
                        $percent = min(100, max(0, (float) $report['progress_percentage']));
                    @endphp
                    <div class="progress">
                        @if($format['progress'] === 'bar')
                            <div class="track">
                                @if($percent > 0)
                                    <div class="fill" style="width: {{ $percent }}%">
                                        @if($percent >= 24)<span style="padding-right: 8pt">{{ $report['progress_percentage'] }}%</span>@endif
                                    </div>
                                @endif
                            </div>
                        @endif
                        <span class="mark" data-mark="layers" style="color: {{ $accentText }}"></span>Report progress
                        @if($format['progress'] !== 'bar' || $percent < 24) &nbsp; {{ $report['progress_percentage'] }}% @endif
                    </div>
                @endif
                @break
            @case('work_summary')
                <h2><span class="mark" data-mark="clipboard"></span>Work summary</h2>
                @if($pairedSummary)
                    <div class="summary"><table><tr>
                        @foreach($summary as $field => [$symbol, $label])
                            <td @if($loop->last) style="border-left:.6pt solid #CBD6DD" @endif>
                                <h3><span class="mark" data-mark="{{ $symbol }}" style="color: {{ $loop->first ? '#227A37' : $accentText }}"></span>{{ $label }}</h3>
                                <p class="narrative wrap">{{ $display($report[$field]) }}</p>
                            </td>
                        @endforeach
                    </tr></table></div>
                @else
                    @foreach($summary as $field => [$symbol, $label])
                        <h3><span class="mark" data-mark="{{ $symbol }}"></span>{{ $label }}</h3>
                        <p class="narrative wrap">{{ $display($report[$field]) }}</p>
                    @endforeach
                @endif
                @break
            @case('work_activities')
                @isset($activities)
                    <h2><span class="mark" data-mark="helmet"></span>Work activities</h2>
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
                        <table class="grid">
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
                <h2><span class="mark" data-mark="team"></span>Workforce</h2>
                @if($conditions && ! $atAGlance)
                    <div class="field">Total workers: {{ $display($report['total_workers_present']) }}
                        @if($showHours) &nbsp; | &nbsp; Total man-hours: {{ $display($report['total_man_hours']) }} @endif
                    </div>
                @elseif($showHours && $report['total_man_hours'] === null)
                    <div class="field">Total man-hours: {{ $missing }}</div>
                @endif
                @if(count($workers))
                    <table class="grid">
                        <thead>
                            <tr>
                                <th>Trade</th>
                                <th class="number" style="width: 20%">Workers</th>
                                @if($showHours)
                                    <th class="number" style="width: 25%">Avg hours per worker</th>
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
                            <tr class="totals">
                                <td>Total</td>
                                <td class="number">{{ $display($report['total_workers_present']) }}</td>
                                @if($showHours)
                                    <td class="number">&mdash;</td>
                                    <td class="number">{{ $display($report['total_man_hours']) }}</td>
                                @endif
                            </tr>
                        </tbody>
                    </table>
                @else
                    <p class="empty">No workforce records.</p>
                @endif
                @break
            @case('materials')
                @isset($materials)
                    <h2><span class="mark" data-mark="box"></span>Material usage</h2>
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
                        <table class="grid">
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
                @if($review)
                    @php
                        $submitted = $report['submitted_at'] ?? null;
                        $reviewed = $report['reviewed_at'] ?? null;
                        $reviewDate = static fn ($date) => $date ? (new DateTimeImmutable($date))->format('j M Y, H:i T') : $missing;
                        $samePerson = !empty($report['creator_name']) && $report['creator_name'] === ($report['submitter_name'] ?? null);
                        $note = $report['review_notes'] ?? null;
                        $bounded = $short(implode('', array_intersect_key($report, $review)), 360);
                        $submissions = array_key_exists('submitter_name', $report) || array_key_exists('submitted_at', $report);
                        $reviewer = array_key_exists('reviewer_name', $report) || array_key_exists('reviewed_at', $report);
                    @endphp
                    <div class="review {{ $bounded ? 'together' : '' }}">
                        @if($approved)
                            <h2><span class="mark" style="width:21pt;height:21pt" data-mark="check"></span>APPROVED</h2>
                        @else
                            <h2 style="background:#E4E9EC;color:{{ $titleColor }}">{{ $statusText }}</h2>
                        @endif
                        <div class="label" style="padding: 6pt 12pt 0">Submission and approval</div>
                        <table style="margin: 6pt 0">
                            <tr>
                                <td>
                                    <span class="label">{{ $samePerson ? 'Prepared / submitted by' : 'Prepared by' }}</span>
                                    <div class="person">{{ $display($report['creator_name'] ?? null) }}</div>
                                    @if(! $samePerson && array_key_exists('submitter_name', $report))
                                        <div>Submitted by: {{ $display($report['submitter_name']) }}</div>
                                    @endif
                                    @if($submissions)<div>{{ $reviewDate($submitted) }}</div>@endif
                                </td>
                                @if($reviewer)
                                <td style="border-left:.65pt solid #CCD6DE">
                                    <span class="label">Reviewed by</span>
                                    <div class="person">{{ $display($report['reviewer_name'] ?? null) }}</div>
                                    {{ $reviewDate($reviewed) }}
                                </td>
                                @endif
                            </tr>
                        </table>
                        @if(array_key_exists('review_notes', $report))
                            <div class="review-note wrap"><strong>Review notes: </strong> &nbsp; {{ $display($note) }}</div>
                        @endif
                    </div>
                @endif
                @break
            @case('site_photographs')
                @if(!empty($photos))
                    @foreach(array_chunk($photos, $pictures['columns'], true) as $pair)
                        @if($loop->first)
                            <div class="together">
                                <h2><span class="mark" data-mark="camera"></span>Site Photographs</h2>
                        @endif
                        <table class="photo-grid">
                            <tbody>
                                <tr>
                                    @foreach($pair as $index => $photo)
                                        <td style="padding-left: {{ $loop->first ? 0 : 5 }}pt; padding-right: {{ $pictures['columns'] === 2 && $loop->first ? 5 : 0 }}pt">
                                            @if($photo['available'])
                                                @php
                                                    // Fit the verified dimensions within a printable card without cropping.
                                                    $scale = min(($pictures['columns'] === 1 ? 190 : 94) / $photo['width'], ($pictures['columns'] === 1 ? 87 : 77) / $photo['height']);
                                                @endphp
                                                <div class="photo-image"><img src="{{ $photo['path'] }}" style="width: {{ $photo['width'] * $scale }}mm; height: {{ $photo['height'] * $scale }}mm;" alt="Photograph"></div>
                                            @else
                                                <div class="photo-unavailable">Photograph unavailable</div>
                                            @endif
                                            @if($pictures['show_captions'] && $manyLines($photo['caption']))
                                                <p class="photo-caption">Caption continues below.</p>
                                            @elseif($pictures['show_captions'] && $photo['caption'] !== null && $photo['caption'] !== '')
                                                <p class="photo-caption">{{ $photo['caption'] }}</p>
                                            @endif
                                            <div class="fine">Photograph {{ $index + 1 }} @if($photo['photo_date']) &nbsp;|&nbsp; {{ (new DateTimeImmutable($photo['photo_date']))->format('j M Y') }} @endif</div>
                                        </td>
                                    @endforeach
                                    @if(count($pair) < $pictures['columns'])<td></td>@endif
                                </tr>
                            </tbody>
                        </table>
                        @if($loop->first)
                            </div>
                        @endif
                        @foreach($pair as $index => $photo)
                            @if($pictures['show_captions'] && $manyLines($photo['caption']))
                                <h3>Photograph {{ $index + 1 }} caption</h3>
                                <p class="narrative wrap">{{ $photo['caption'] }}</p>
                            @endif
                        @endforeach
                    @endforeach
                @endif
                @break
            @case('notes')
                <h2><span class="mark" data-mark="clipboard"></span>Site observations</h2>
                @foreach(array_chunk($groups[$position], 2) as $pair)
                    @php
                        // Unbounded notes must stay in normal flow: table rows are indivisible in Dompdf.
                        $cards = collect($pair)->every(fn ($item) => $short(implode('', array_intersect_key($report, $item[2])), 400));
                    @endphp
                    @if($cards)
                        <table class="note-grid"><tr>
                    @endif
                    @foreach($pair as [$symbol, $label, $values])
                        @if($cards && !$loop->first)<td class="gutter"></td>@endif
                        @if($cards)<td class="note" style="width: {{ 98.7 / count($pair) }}%">@else<div class="note">@endif
                            <div class="note-title"><span class="mark" data-mark="{{ $symbol }}"></span>{{ $label }}</div>
                            <div class="note-body">
                                @foreach($values as $key => $field)
                                    <div class="field wrap"><span class="bullet"></span>@if(count($values) > 1)<b>{{ $field }}:</b> @endif<span class="record">{{ $display($report[$key]) }}</span></div>
                                @endforeach
                            </div>
                        @if($cards)</td>@else</div>@endif
                    @endforeach
                    @if($cards)
                        </tr></table>
                    @endif
                @endforeach
                @break
        @endswitch
    @endforeach
    @if($wideFooter || mb_strlen($foot) > 68)<p class="wrap">{{ $footerText }}</p>@endif
    @if($flowContacts)
        <h3>Company contacts</h3>
        <p class="wrap">{{ $contactText }}</p>
    @endif
</body>
</html>
