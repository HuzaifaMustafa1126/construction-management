<?php

namespace App\Services;

use Dompdf\Canvas;
use Dompdf\Dompdf;
use Dompdf\FontMetrics;

class DailySiteReportPdfPageNumbers
{
    /** Apply after rendering the trusted report template and before output. */
    public static function apply(Dompdf $document, ?array $presentation = null): void
    {
        if (($presentation['settings']['footer']['page_numbering'] ?? 'page_of_total') === 'none') {
            return;
        }

        $document->getCanvas()->page_script(function (int $page, int $total, Canvas $canvas, FontMetrics $metrics): void {
            $font = $metrics->getFont('DejaVu Sans', 'normal');
            $label = "Page {$page} of {$total}";
            $size = 8;
            $rightMargin = 15 * 72 / 25.4;
            $x = $canvas->get_width() - $rightMargin - $metrics->getTextWidth($label, $font, $size);
            $canvas->text($x, $canvas->get_height() - 40, $label, $font, $size, [0.27, 0.34, 0.38]);
        });
    }
}
