<?php

namespace App\Http\Controllers\ResidentManagement\Demographic;

use App\Http\Controllers\Controller;
use App\Models\HouseholdManagement\SupportingDocument;
use App\Models\Logs\Action;
use App\Models\UserManagement\User;
use App\Repositories\Interfaces\Logs\AuditLogRepositoryInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Supporting document names for household head assignments and the Solo
 * Parent certificate: search, and
 * add a document type that is not listed yet.
 */
class SupportingDocumentController extends Controller
{
    public function __construct(
        protected AuditLogRepositoryInterface $auditLogRepository,
    ) {}

    /**
     * GET /api/v1/supporting-documents?search=
     */
    public function index(Request $request): JsonResponse
    {
        $this->authorizeHousehold($request->user());

        $search = trim((string) $request->query('search', ''));

        $items = SupportingDocument::query()
            ->when($search !== '', fn ($query) => $query->whereRaw('LOWER(supporting_document_name) LIKE ?', ['%'.mb_strtolower($search).'%']))
            ->orderBy('supporting_document_name')
            ->limit(20)
            ->get()
            ->map(fn (SupportingDocument $document): array => self::row($document))
            ->all();

        return response()->json(['items' => $items]);
    }

    /**
     * POST /api/v1/supporting-documents
     */
    public function store(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $this->authorizeHousehold($user);

        $name = Str::of((string) $request->input('supporting_document_name', ''))->squish()->toString();
        $request->merge(['supporting_document_name' => $name]);
        $request->validate([
            'supporting_document_name' => ['required', 'string', 'min:2', 'max:150'],
        ], [
            'supporting_document_name.required' => 'Supporting document name is required.',
            'supporting_document_name.max' => 'Supporting document name must not exceed 150 characters.',
        ]);

        $existing = SupportingDocument::query()
            ->whereRaw('LOWER(supporting_document_name) = ?', [mb_strtolower($name)])
            ->first();

        if ($existing instanceof SupportingDocument) {
            return response()->json(['item' => self::row($existing)]);
        }

        $document = SupportingDocument::query()->create(['supporting_document_name' => $name]);

        $this->auditLogRepository->log(
            performedByUserId: $user->user_id,
            actionId: Action::CREATE,
            recordId: $document->supporting_document_id,
            description: 'Create supporting document',
            oldValue: null,
            newValue: $name,
            target: 'record',
            entity: 'supporting_document',
        );

        return response()->json(['item' => self::row($document)], 201);
    }

    /**
     * @return array{id: int, label: string}
     */
    public static function row(SupportingDocument $document): array
    {
        return [
            'id' => (int) $document->supporting_document_id,
            'label' => (string) $document->supporting_document_name,
        ];
    }

    private function authorizeHousehold(?User $user): void
    {
        $allowed = $user instanceof User && ($user->isAdmin()
            || $user->hasPermission('household.create')
            || $user->hasPermission('household.update')
            || $user->hasPermission('resident.create')
            || $user->hasPermission('resident.update')
            || $user->hasPermission('certificate.create'));

        abort_unless($allowed, 403, 'You cannot manage supporting documents.');
    }
}
