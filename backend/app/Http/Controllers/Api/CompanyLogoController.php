<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CompanyDocumentSetting;
use App\Services\CompanyLogo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

class CompanyLogoController extends Controller
{
    public function __construct(private readonly CompanyLogo $logos) {}

    public function show(Request $request): Response
    {
        Gate::authorize('viewAny', CompanyDocumentSetting::class);
        $this->validateScope($request);
        $logo = $this->logos->current();
        abort_unless($logo, 404, 'Company logo unavailable.');

        return response($logo['png'], 200, [
            'Content-Type' => 'image/png',
            'Content-Disposition' => 'inline; filename="company-logo.png"',
            'Content-Length' => strlen($logo['png']),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        Gate::authorize('manage', CompanyDocumentSetting::class);
        $this->validateScope($request);
        $data = $request->validate(['logo' => ['required', 'file', 'max:2048']]);

        return $this->respond($this->logos->change($request->user(), $data['logo']));
    }

    public function destroy(Request $request): JsonResponse
    {
        Gate::authorize('manage', CompanyDocumentSetting::class);
        $this->validateScope($request);

        return $this->respond($this->logos->change($request->user(), null));
    }

    private function validateScope(Request $request): void
    {
        $request->validate(['company_id' => ['missing'], 'id' => ['missing'], 'path' => ['missing'], 'url' => ['missing']]);
    }

    private function respond(?array $logo): JsonResponse
    {
        return response()->json(['data' => ['has_logo' => $logo !== null, 'logo' => $logo]])
            ->header('Cache-Control', 'private, no-store');
    }
}
