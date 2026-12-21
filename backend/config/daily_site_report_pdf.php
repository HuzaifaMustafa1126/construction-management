<?php

return [
    'enabled' => env('DAILY_REPORT_PDF_ENABLED', false),
    // Native-process memory and host supervision require deployment acceptance.
    'runtime_verified' => env('DAILY_REPORT_PDF_RUNTIME_VERIFIED', false),
    'php_binary' => env('DAILY_REPORT_PDF_PHP_BINARY', PHP_SAPI === 'cli' ? PHP_BINARY : null),
    'load_gd' => false,
    'rate_per_minute' => 5,
    'limits' => [
        'photos' => 20,
        'embedded_image_edge' => 1600,
        'original_bytes' => 10 * 1024 * 1024,
        'original_edge' => 8192,
        'original_pixels' => 16000000,
        'normalized_pixels' => 20000000,
        'normalized_bytes' => 12 * 1024 * 1024,
        'text_bytes' => 1536 * 1024,
        'pdf_bytes' => 20 * 1024 * 1024,
        'workspace_bytes' => 64 * 1024 * 1024,
        'memory_bytes' => 256 * 1024 * 1024,
        'deadline_seconds' => 30,
    ],
];
