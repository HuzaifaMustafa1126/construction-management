<?php

return [
    'daily_site_report' => [
        'template_id' => 'daily_site_report_premium',
        'schema_version' => 1,
        'mandatory_sections' => ['report_identity', 'project_information', 'work_summary'],
        'section_order' => [
            'site_conditions', 'reported_progress', 'workforce', 'work_activities', 'materials',
            'site_photographs', 'issues_and_delays', 'safety_notes', 'visitor_notes', 'general_notes', 'review_information',
        ],
        'defaults' => [
            'branding' => ['primary_color' => '#18344A', 'accent_color' => '#C2410C', 'background_color' => '#FFFFFF'],
            'header' => [
                'heading' => 'Daily Site Report', 'subtitle' => null, 'show_logo' => false,
                'show_company_information' => true, 'report_number' => 'labelled', 'report_date' => 'iso',
            ],
            'footer' => ['text' => null, 'show_company_contacts' => false, 'page_numbering' => 'page_of_total'],
            'formatting' => [
                'paper' => 'a4_portrait', 'typography' => 'dejavu_sans', 'spacing' => 'comfortable',
                'header_style' => 'rule', 'section_heading' => 'professional', 'progress' => 'bar',
            ],
            'photographs' => ['columns' => 2, 'show_captions' => true],
        ],
        'options' => [
            'branding.background_color' => ['#FFFFFF'],
            'header.show_logo' => [false, true],
            'header.report_number' => ['labelled', 'compact'],
            'header.report_date' => ['iso', 'long'],
            'footer.page_numbering' => ['none', 'page_of_total'],
            'formatting.paper' => ['a4_portrait'],
            'formatting.typography' => ['dejavu_sans'],
            'formatting.spacing' => ['compact', 'comfortable'],
            'formatting.header_style' => ['rule', 'panel'],
            'formatting.section_heading' => ['professional', 'plain'],
            'formatting.progress' => ['text', 'bar'],
            'photographs.columns' => [1, 2],
        ],
    ],
];
