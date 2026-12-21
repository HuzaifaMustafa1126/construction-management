<?php

return [
    // Provisional delivery budgets. Image, workspace, memory and process
    // deadlines require enforcement and benchmarking in subsequent increments.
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
