<?php

namespace App\Services;

use Dompdf\Canvas;
use Dompdf\Dompdf;
use Dompdf\Frame;

final class DailySiteReportPdfIcons
{
    // Local 24-unit polylines. Only the trusted Blade view can select a mark.
    private const STROKES = [
        'building' => ['2 22 2 7 13 2 13 22 2 22', '13 10 22 14 22 22 13 22', '6 9 6 10', '10 7 10 8', '6 13 6 14', '10 11 10 12', '10 15 10 16', '6 17 6 18', '17 16 17 18'],
        'weather' => ['12 1 12 4', '12 20 12 23', '1 12 4 12', '20 12 23 12', '4 4 6 6', '18 18 20 20', '4 20 6 18', '18 6 20 4'],
        'temperature' => ['8 14 8 5 9 3 11 2 13 3 14 5 14 14', '11 7 11 17', '17 6 20 6', '17 10 19 10'],
        'helmet' => ['4 16 4 13 5 10 9 6', '15 6 19 10 20 13 20 16', '10 12 9 5 12 4 15 5 14 12', '2 16 22 16 22 20 2 20 2 16'],
        'clock' => ['12 6 12 12 17 15'],
        'layers' => ['2 7 12 2 22 7 12 12 2 7', '2 12 12 17 22 12', '2 17 12 22 22 17'],
        'clipboard' => ['8 5 4 5 4 22 20 22 20 5 16 5', '8 3 16 3 16 7 8 7 8 3', '8 11 16 11', '8 15 16 15'],
        'team' => ['5 21 5 16 8 13 16 13 19 16 19 21 5 21', '2 16 2 12 5 10', '22 16 22 12 19 10'],
        'box' => ['12 2 22 7 22 17 12 22 2 17 2 7 12 2', '2 7 12 12 22 7', '12 12 12 22'],
        'camera' => ['2 7 7 7 9 4 15 4 17 7 22 7 22 21 2 21 2 7'],
        'alert' => ['12 2 23 21 1 21 12 2', '12 9 12 14', '12 17 12 17.6'],
        'shield' => ['12 2 21 6 20 15 17 19 12 22 7 19 4 15 3 6 12 2', '8 12 11 15 16 9'],
        'person' => ['3 21 4 17 7 14 17 14 20 17 21 21 3 21'],
        'notes' => ['4 2 20 2 20 15 13 22 4 22 4 2', '13 22 13 15 20 15', '8 7 16 7', '8 11 15 11'],
        'check' => ['6 12 10 16 18 8'],
        'pending' => ['12 2 12 6', '19 5 17 7', '22 12 18 12', '19 19 17 17', '12 22 12 18', '5 19 7 17', '2 12 6 12', '5 5 7 7'],
        'progress' => ['2 18 7 12 11 15 21 5', '15 5 21 5 21 11'],
    ];

    private const RINGS = [
        'team' => [[12, 7, 4], [4, 7, 2], [20, 7, 2]],
        'camera' => [[12, 14, 4.5]],
        'temperature' => [[11, 17, 4.5], [11, 17, 1.4]],
        'person' => [[12, 7, 4]],
        'clock' => [[12, 12, 10]],
        'weather' => [[12, 12, 5]],
        'check' => [[12, 12, 10]],
    ];

    public static function register(Dompdf $document): void
    {
        $document->setCallbacks([['event' => 'end_frame', 'f' => static function (Frame $frame, Canvas $canvas): void {
            $node = $frame->get_node();
            if (! $node instanceof \DOMElement || ! $node->hasAttribute('data-mark')) {
                return;
            }

            $id = $node->getAttribute('data-mark');
            [$x, $y, $width, $height] = $frame->get_border_box();
            $color = $frame->get_style()->color;
            if ($id === 'angle') {
                $color = $frame->get_style()->border_bottom_color;
                $canvas->polygon([$x + $width * .93, $y, $x + $width, $y, $x + $width, $y + $height, $x + $width * .85, $y + $height], $color, null, [], true);

                return;
            }

            // Dompdf centers inline blocks at 40% of the line box. Align with
            // the DejaVu Sans cap center, leaving standalone table symbols alone.
            if ($node->getAttribute('class') === 'mark') {
                $y += .26 * $frame->get_style()->font_size;
            }

            $unit = min($width, $height) / 24;
            foreach (self::STROKES[$id] ?? [] as $path) {
                $points = explode(' ', $path);
                for ($i = 2; $i < count($points); $i += 2) {
                    $canvas->line($x + $unit * $points[$i - 2], $y + $unit * $points[$i - 1],
                        $x + $unit * $points[$i], $y + $unit * $points[$i + 1], $color, 1.8 * $unit, [], 'round');
                }
            }
            foreach (self::RINGS[$id] ?? [] as [$cx, $cy, $radius]) {
                $canvas->circle($x + $unit * $cx, $y + $unit * $cy, $radius * $unit, $color, 1.8 * $unit);
            }
        }]]);
    }
}
