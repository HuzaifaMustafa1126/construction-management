<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\DailySiteReportPdfRenderer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class DailySiteReportPdfController extends Controller
{
    public function __invoke(Request $request, int $id, int $reportId, DailySiteReportPdfRenderer $renderer): Response|JsonResponse
    {
        try {
            $result = $renderer->render($request->user(), $id, $reportId);

            return response($result['bytes'], 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'attachment; filename="'.$result['filename'].'"',
                'Cache-Control' => 'private, no-store',
                'X-Content-Type-Options' => 'nosniff',
                'Content-Length' => (string) strlen($result['bytes']),
            ]);
        } catch (HttpExceptionInterface $exception) {
            return response()->json(['message' => match ($exception->getStatusCode()) {
                401 => 'Unauthenticated.',
                403 => 'This action is unauthorized.',
                404 => 'Daily site report not found.',
                409 => 'The daily site report is not exportable or has changed. Refresh the report.',
                422 => 'The report exceeds the PDF export limits.',
                429 => 'Too many PDF export requests.',
                default => 'PDF export is unavailable. Retry the request.',
            }], $exception->getStatusCode(), $exception->getHeaders());
        } catch (Throwable $exception) {
            report($exception);

            return response()->json(['message' => 'The PDF export could not be completed.'], 500);
        }
    }
}
