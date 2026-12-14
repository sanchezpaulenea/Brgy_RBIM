<?php

namespace App\Http\Controllers;

use App\Http\Requests\Certificate\CertificatePreviewRequest;
use App\Http\Requests\Certificate\SearchCertificateResidentRequest;
use App\Http\Requests\Certificate\StoreCertificateRequest;
use App\Models\Certificate\Certificate;
use App\Models\ResidentManagement\Demographic\Resident;
use App\Models\UserManagement\User;
use App\Services\CertificateService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CertificateController extends Controller
{
    public function __construct(
        protected CertificateService $certificateService,
    ) {}

    /**
     * GET /api/v1/certificates/types
     */
    public function types(): JsonResponse
    {
        $this->authorize('viewAny', Certificate::class);

        return response()->json([
            'types' => $this->certificateService->listTypes(),
        ]);
    }

    /**
     * GET /api/v1/certificates/residents
     */
    public function residents(SearchCertificateResidentRequest $request): JsonResponse
    {
        $this->authorize('viewAny', Certificate::class);

        $typeId = $request->validated('type_of_certificate_id');

        return response()->json([
            'residents' => $this->certificateService->searchResidents(
                $request->string('search')->toString(),
                is_numeric($typeId) ? (int) $typeId : null,
            ),
        ]);
    }

    /**
     * GET /api/v1/certificates/candidates?type_of_certificate_id=
     */
    public function candidates(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Certificate::class);

        $validated = $request->validate([
            'type_of_certificate_id' => ['required', 'integer', 'exists:type_of_certificate,type_of_certificate_id'],
        ]);

        return response()->json($this->certificateService->candidates((int) $validated['type_of_certificate_id']));
    }

    /**
     * GET /api/v1/certificates/residents/{resident}/eligibility
     */
    public function eligibility(Request $request, Resident $resident): JsonResponse
    {
        $this->authorize('viewAny', Certificate::class);

        $validated = $request->validate([
            'type_of_certificate_id' => ['required', 'integer', 'exists:type_of_certificate,type_of_certificate_id'],
        ]);

        return response()->json([
            'resident' => $this->certificateService->residentRow(
                $resident,
                $this->certificateService->findType((int) $validated['type_of_certificate_id']),
            ),
        ]);
    }

    /**
     * GET /api/v1/certificates/residents/{resident}/related
     *
     * Household and clan members who may represent or vouch for the resident.
     */
    public function related(Request $request, Resident $resident): JsonResponse
    {
        $this->authorize('viewAny', Certificate::class);

        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
        ], [
            'search.max' => 'Resident search must not exceed 100 characters.',
        ]);

        return response()->json(
            $this->certificateService->relatedResidents($resident, $validated['search'] ?? null),
        );
    }

    /**
     * GET /api/v1/certificates/history
     */
    public function historyIndex(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Certificate::class);

        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ], [
            'search.max' => 'Resident search must not exceed 100 characters.',
        ]);

        return response()->json(
            $this->certificateService->historyResidents(
                isset($validated['search']) ? trim((string) $validated['search']) : null,
                max(1, (int) ($validated['page'] ?? 1)),
            ),
        );
    }

    /**
     * GET /api/v1/certificates/residents/{resident}/history
     */
    public function history(Request $request, Resident $resident): JsonResponse
    {
        $this->authorize('viewAny', Certificate::class);

        return response()->json(
            $this->certificateService->history($resident, max(1, $request->integer('page', 1))),
        );
    }

    /**
     * POST /api/v1/certificates/preview
     */
    public function preview(CertificatePreviewRequest $request): JsonResponse
    {
        $this->authorize('viewAny', Certificate::class);
        $this->authorizeOverrides($request);

        /** @var User $user */
        $user = $request->user();

        return response()->json(
            $this->certificateService->preview($request->validated(), $user),
        );
    }

    /**
     * POST /api/v1/certificates
     */
    public function store(StoreCertificateRequest $request): Response
    {
        $this->authorize('create', Certificate::class);
        $this->authorizeOverrides($request);

        /** @var User $user */
        $user = $request->user();

        $payload = $request->validated();
        $payload['attach_pb_signature'] = $request->boolean('attach_pb_signature');

        $issued = $this->certificateService->issue($payload, $user);

        return $this->pdfResponse($issued);
    }

    /**
     * PATCH /api/v1/certificates/{certificate}
     */
    public function update(StoreCertificateRequest $request, Certificate $certificate): Response
    {
        $this->authorize('edit', Certificate::class);
        $this->authorizeOverrides($request);

        /** @var User $user */
        $user = $request->user();

        $payload = $request->validated();
        $payload['attach_pb_signature'] = $request->boolean('attach_pb_signature');

        return $this->pdfResponse($this->certificateService->revise($payload, $certificate, $user));
    }

    /**
     * GET /api/v1/certificates/signature
     */
    public function signature(): StreamedResponse
    {
        $this->authorize('viewAny', Certificate::class);

        return $this->certificateService->signatureResponse();
    }

    /**
     * @param  array{pdf: string, certificate_id: int, filename: string, warnings?: list<string>}  $issued
     */
    private function pdfResponse(array $issued): Response
    {
        $headers = [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$issued['filename'].'"',
            'X-Certificate-Id' => (string) $issued['certificate_id'],
        ];

        $warnings = $issued['warnings'] ?? [];

        if ($warnings !== []) {
            $headers['X-Certificate-Warning'] = implode(' ', $warnings);
        }

        return response($issued['pdf'], 200, $headers);
    }

    private function authorizeOverrides(CertificatePreviewRequest|StoreCertificateRequest $request): void
    {
        if ($request->overrideValues() === []) {
            return;
        }

        $this->authorize('edit', Certificate::class);
    }
}
