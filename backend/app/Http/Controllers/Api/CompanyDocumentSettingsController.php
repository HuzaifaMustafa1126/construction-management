<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\WriteCompanyDocumentSettingsRequest;
use App\Http\Resources\Api\V1\CompanyDocumentSettingsResource;
use App\Models\CompanyDocumentSetting;
use App\Services\CompanyDocumentSettingsService;
use App\Services\DailySiteReportPdfRenderer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

class CompanyDocumentSettingsController extends Controller
{
    public function __construct(private readonly CompanyDocumentSettingsService $settings) {}

    public function preview(Request $request, DailySiteReportPdfRenderer $renderer): Response
    {
        Gate::authorize('viewAny', CompanyDocumentSetting::class);
        abort_unless($request->isJson() && ! $request->query->count(), 422, 'Expected a JSON configuration.');
        abort_if(strlen($request->getContent()) > 32768, 413);
        $input = validator(['candidate' => $request->json()->all()], [
            'candidate' => ['required', 'array:audience,template_id,schema_version,settings'],
            'candidate.audience' => ['required', 'string', 'in:internal,client'],
            'candidate.template_id' => ['required', 'string'],
            'candidate.schema_version' => ['required', 'integer'],
            'candidate.settings' => ['required', 'array'],
        ])->validate()['candidate'];
        $pdf = $renderer->preview($request->user(), $input);

        return response($pdf['bytes'], 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$pdf['filename'].'"',
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function show(Request $request, string $documentType): JsonResponse
    {
        return $this->respond($this->settings->resolve($request->user(), $documentType));
    }

    public function update(WriteCompanyDocumentSettingsRequest $request, string $documentType): JsonResponse
    {
        $input = $request->validated();

        return $this->respond($this->settings->save($request->user(), $documentType, $input['template_id'],
            $input['schema_version'], $input['settings'], $request->expectedRevision()));
    }

    public function destroy(WriteCompanyDocumentSettingsRequest $request, string $documentType): JsonResponse
    {
        return $this->respond($this->settings->reset($request->user(), $documentType, $request->expectedRevision()));
    }

    private function respond(array $settings): JsonResponse
    {
        return (new CompanyDocumentSettingsResource($settings))->response()
            ->setEtag((string) $settings['revision'])->header('Cache-Control', 'private, no-store');
    }
}
