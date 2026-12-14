<?php

namespace App\Http\Controllers\BarangayPersonnel;

use App\Http\Controllers\Controller;
use App\Http\Requests\BarangayPersonnel\StorePersonnelRequest;
use App\Http\Requests\BarangayPersonnel\UpdatePersonnelRequest;
use App\Models\BarangayPersonnel\BarangayPersonnel;
use App\Models\UserManagement\User;
use App\Models\ResidentManagement\Demographic\Resident;
use App\Repositories\Interfaces\ResidentManagement\Demographic\ResidentRepositoryInterface;
use App\Services\BarangayPersonnel\BarangayPersonnelService;
use App\Services\BarangayPersonnel\PersonnelEligibility;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PersonnelController extends Controller
{
    public function __construct(
        protected BarangayPersonnelService $personnelService,
        protected PersonnelEligibility $eligibility,
        protected ResidentRepositoryInterface $residentRepository,
    ) {}

    /**
     * GET /api/v1/barangay-personnel/resident-candidates?search=
     *
     * Residents matching the search, with what keeps each one from a
     * general or an SK position.
     */
    public function residentCandidates(Request $request): JsonResponse
    {
        $this->authorize('create', BarangayPersonnel::class);

        $validated = $request->validate([
            'search' => ['required', 'string', 'min:2', 'max:100'],
        ]);

        $items = $this->residentRepository
            ->searchByName($validated['search'], 20)
            ->map(fn (Resident $resident): array => $this->eligibility->assess($resident))
            ->values()
            ->all();

        return response()->json(['items' => $items]);
    }

    /**
     * GET /api/v1/barangay-personnel
     */
    public function index(): JsonResponse
    {
        $this->authorize('viewAny', BarangayPersonnel::class);

        return response()->json([
            'items' => $this->personnelService->listPersonnel(),
        ]);
    }

    /**
     * POST /api/v1/barangay-personnel
     */
    public function store(StorePersonnelRequest $request): JsonResponse
    {
        $this->authorize('create', BarangayPersonnel::class);

        /** @var User $performedBy */
        $performedBy = $request->user();

        $item = $this->personnelService->createPersonnel(
            $performedBy,
            $request->validated(),
        );

        return response()->json([
            'message' => 'Barangay personnel created successfully.',
            'item' => $item,
        ], 201);
    }

    /**
     * PATCH /api/v1/barangay-personnel/{personnel}
     */
    public function update(UpdatePersonnelRequest $request, BarangayPersonnel $personnel): JsonResponse
    {
        $this->authorize('update', $personnel);

        /** @var User $performedBy */
        $performedBy = $request->user();

        $item = $this->personnelService->updatePersonnel(
            $performedBy,
            $personnel,
            $request->validated(),
        );

        return response()->json([
            'message' => 'Barangay personnel updated successfully.',
            'item' => $item,
        ]);
    }
}
