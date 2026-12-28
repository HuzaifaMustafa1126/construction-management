<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\WriteCompanyDocumentSettingsRequest;
use App\Http\Resources\Api\V1\CompanyDocumentSettingsResource;
use App\Services\CompanyDocumentSettingsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CompanyDocumentSettingsController extends Controller
{
    public function __construct(private readonly CompanyDocumentSettingsService $settings) {}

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
