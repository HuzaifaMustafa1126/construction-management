<?php

return [
    'show_warnings' => false,
    'convert_entities' => false,
    'public_path' => base_path('vendor/dompdf/dompdf/lib/fonts'),
    'options' => [
        // The delivery service will provision an isolated workspace for each export
        // and narrow these options to that workspace before constructing a renderer.
        'font_dir' => storage_path('app/private/daily-report-pdf'),
        'font_cache' => storage_path('app/private/daily-report-pdf'),
        'temp_dir' => storage_path('app/private/daily-report-pdf'),
        // Until a specific export workspace is allocated, only bundled assets are readable.
        'chroot' => [base_path('vendor/dompdf/dompdf/lib/fonts')],
        'allowed_protocols' => ['file://' => ['rules' => []]],
        'enable_remote' => false,
        'allowed_remote_hosts' => [],
        'enable_php' => false,
        'enable_javascript' => false,
        'log_output_file' => null,
        'enable_font_subsetting' => true,
        'pdf_backend' => 'CPDF',
        'default_media_type' => 'print',
        'default_paper_size' => 'a4',
        'default_paper_orientation' => 'portrait',
        'default_font' => 'DejaVu Sans',
        'dpi' => 96,
    ],
];
