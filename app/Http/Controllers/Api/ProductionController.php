<?php

namespace App\Http\Controllers\Api;

use App\Enums\ProductionType;
use App\Traits\Filter;
use App\Models\Production;
use App\Traits\CommonCRUD;
use App\Enums\UserRoleType;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use App\Http\Controllers\Controller;
use Maatwebsite\Excel\Facades\Excel;
use App\Exports\ProductionSummaryExport;
use Illuminate\Support\Facades\Validator;
use App\Exports\UserProductionSummaryExport;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use App\Services\Production\ProductionApproveService;
use App\Services\Production\ProductionRequirementService;

class ProductionController extends Controller
{
    use Filter, CommonCRUD;

    private ProductionApproveService $productionApproveService;
    private ProductionRequirementService $productionRequirementService;

    public function __construct(
        ProductionApproveService $productionApproveService,
        ProductionRequirementService $productionRequirementService,
    ) {
        $this->productionApproveService = $productionApproveService;
        $this->productionRequirementService = $productionRequirementService;
    }

    /**
     * نیازمندی‌های گزارش تولید با مقادیر پیش‌فرض و مصرف واقعی ثبت‌شده
     */
    public function requirements(Production $production): JsonResponse
    {
        return response()->json([
            'requirements' => $this->productionRequirementService->resolveRequirements($production)
        ]);
    }

    /**
     * Display a listing of the resource.
     *
     * @param Request $request
     * @return JsonResponse
     */
    public function index(Request $request): JsonResponse
    {
        $config = [
            'returnModelQuery' => true,
            'filterKeys' => ['production_date'],
            'filterKeysExact'=> [
                'type',
                'user_id',
                'recorded_by',
                'color_id',
                'fabric_id',
                'product_id',
                'production_date',
                'product_part_id'
            ],
            'eagerLoads' => [
                'user', // deprecated
                'operator',
                'recorder',
                'color',
                'fabric',
                'product',
                'approver',
                'productPart',
                'downtimeReason',
                'equipment',
            ],
            'scopes'=> [
                'approved',
                'unapproved',
                'approvedBy'
            ],
        ];

        $data = $this->commonIndex($request, Production::class, $config);
        $modelQuery = $data['modelQuery'];
        $responseWithAttachedCollection = $data['responseWithAttachedCollection'];

        $requestedRole = $request->input('role');

        if ($requestedRole) {
            $role = Role::where('name', $requestedRole)->first();

            if (!$role) {
                return response()->json([
                    'نقش مورد نظر یافت نشد.'
                ], Response::HTTP_BAD_REQUEST);
            }

            $modelQuery->whereHas('user', function ($query) use ($role) {
                $query->whereHas('roles', function ($roleQuery) use ($role) {
                    $roleQuery->where('role_id', $role->id);
                });
            });
        }

        $modelQuery->orderBy('production_date', 'desc')
            ->orderBy('id', 'desc');

        return $responseWithAttachedCollection($modelQuery);
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param Request $request
     * @return JsonResponse
     * @throws ValidationException
     */
    public function store(Request $request): JsonResponse
    {
        $user = $request->user();

        $workerRoles = [
            UserRoleType::PetalPressOperator->value,
            UserRoleType::ColoringWorker->value,
            UserRoleType::MoldingWorker->value
        ];

        $roleToType = [
            UserRoleType::PetalPressOperator->value   => ProductionType::Cutting,
            UserRoleType::ColoringWorker->value => ProductionType::Coloring,
            UserRoleType::MoldingWorker->value  => ProductionType::Molding,
            UserRoleType::Assembler->value      => ProductionType::Assembling,
        ];

        $rolesCanCreateProductionForOther = [
            UserRoleType::Manager->value,
            UserRoleType::SalesManager->value,
            UserRoleType::ProductManager->value
        ];
        $canCreateProductionForOther = $user->getRoleNames()->intersect($rolesCanCreateProductionForOther)->isNotEmpty();

        $roleNames = $user->getRoleNames();
        $selectedRole = $roleNames
            ->intersect(array_keys($roleToType))
            ->first();

        if ($canCreateProductionForOther && $request->filled('role')) {
            $selectedRole = $request->input('role');
        }

        $isWorker = in_array($selectedRole, $workerRoles, true);
        $isAssembler = $selectedRole === UserRoleType::Assembler->value;

        $productionType = $roleToType[$selectedRole] ?? null;

        if (!$productionType) {
            return response()->json([
                'message' => 'نقش کاربر قابل نگاشت به نوع تولید نیست'
            ], 422);
        }

        $baseRules = [
            'user_id' => 'required|exists:users,id',
            'bunch_count' => 'required|numeric|min:0.01',
            'description' => 'nullable|string',
            'production_date' => [
                'required',
                'date_format:Y-m-d',
                ($isWorker || $isAssembler) ? 'before_or_equal:' . Carbon::now()->format('Y-m-d') : ''
            ],
            'downtime_reason_id' => 'nullable|exists:downtime_reasons,id',
            'downtime_duration' => 'nullable|integer|min:0',
            'equipment_id' => 'nullable|exists:equipments,id',
        ];

        if ($isAssembler) {
            $baseRules['product_id'] = 'required|exists:products,id';
        } else {
            $baseRules['product_part_id'] = 'required|exists:product_parts,id';
        }

        $validated = Validator::make($request->all(), $baseRules)->validate();

        if ($selectedRole === UserRoleType::PetalPressOperator->value) {
            $request->validate([
                'fabric_id' => 'required|exists:fabrics,id'
            ]);
            $validated['fabric_id'] = $request->input('fabric_id');
        }

        if ($selectedRole === UserRoleType::ColoringWorker->value) {
            $request->validate([
                'color_id' => 'required|exists:colors,id'
            ]);
            $validated['color_id'] = $request->input('color_id');
        }

        if ($selectedRole === UserRoleType::MoldingWorker->value) {
            $request->validate([
                'color_id' => 'required|exists:colors,id'
            ]);
            $validated['color_id'] = $request->input('color_id');
        }

        $validated['type'] = $productionType->value;
        $validated['recorded_by'] = $user->id;

        $production = Production::create($validated);

        if ($canCreateProductionForOther) {
            try {
                DB::transaction(function () use ($production, $user) {
                    $this->productionApproveService->approve($production, $user);
                });
            } catch (\Throwable $e) {

                \Log::info('Throwable', [
                    '$e' => $e,
                ]);

                return response()->json([
                    'message' => 'خطا در تایید خودکار تولید',
                    'errors' => [$e->getMessage()]
                ], 422);
            }
        }

        return $this->show($production->id);
    }

    /**
     * Display the specified resource.
     *
     * @param int $id
     * @return JsonResponse
     */
    public function show(int $id): JsonResponse
    {
        $production = Production::with([
            'user', // deprecated
            'operator',
            'productPart',
            'fabric',
            'color',
            'downtimeReason',
            'equipment'
        ])->findOrFail($id);

        return $this->jsonResponseOk($production);
    }

    /**
     * Update the specified resource in storage.
     *
     * @param Request $request
     * @param Production $production
     * @return JsonResponse
     */
    public function update(Request $request, Production $production): JsonResponse
    {
        if ($production->is_confirmed) {
            return response()->json([
                'message' => 'خطا',
                'errors' => [
                    'update_permission' => 'این گزارش تولید تایید شده است و امکان ویرایش ندارد.'
                ]
            ], 403);
        }

        $user = auth()->user();

        $rolesCanUpdateProductionForOther = [
            UserRoleType::Manager->value,
            UserRoleType::SalesManager->value,
            UserRoleType::ProductManager->value,
        ];
        $userHasAdminPrivileges = $user->getRoleNames()->intersect($rolesCanUpdateProductionForOther)->isNotEmpty();

        if (!$userHasAdminPrivileges && $user->id !== $production->user_id) {
            return response()->json([
                'message' => 'خطا',
                'errors' => [
                    'update_permission' => 'شما مجوز ویرایش این گزارش تولید را ندارید.'
                ]
            ], 403);
        }

        $request->validate([
            'user_id' => 'sometimes|required|exists:users,id',
            'product_part_id' => 'sometimes|required|exists:product_parts,id',
            'fabric_id' => 'sometimes|nullable|exists:fabrics,id',
            'color_id' => 'sometimes|nullable|exists:colors,id',
            'production_date' => 'sometimes|required|date_format:Y-m-d',
            'bunch_count' => 'sometimes|required|numeric|min:0.01',
            'description' => 'sometimes|nullable|string',
            'downtime_reason_id' => 'sometimes|nullable|exists:downtime_reasons,id',
            'downtime_duration' => 'sometimes|nullable|integer|min:0',
            'equipment_id' => 'sometimes|nullable|exists:equipments,id',
        ]);

        return $this->commonUpdate($request, $production);
    }

    /**
     * Remove the specified resource from storage.
     *
     * @param Production $production
     * @return JsonResponse
     */
    public function destroy(Production $production): JsonResponse
    {
        return $this->commonDestroy($production);
    }

    /**
     * Approve a production record.
     *
     * @param Request $request
     * @param Production $production
     * @return JsonResponse
     */
    public function approve(Request $request, Production $production): JsonResponse
    {
        $approver = $request->user();

        if (!$approver->hasAnyRole([
            UserRoleType::Manager,
            UserRoleType::Accountant,
            UserRoleType::MiddleWorker
        ])) {
            return response()->json([
                'message' => 'خطا در تایید تولید',
                'errors' => [
                    'permission' => 'شما اجازه تأیید تولیدات را ندارید.'
                ]
            ], 403);
        }

        try {
            DB::transaction(function () use ($production, $approver, $request) {
                $this->productionApproveService->approve(
                    $production,
                    $approver,
                    $request->input('requirements', [])
                );
            });

            return response()->json([
                'message' => 'تولید با موفقیت تأیید شد.',
//            'production' => $production->load('approver:id,firstname,lastname')
            ]);
        } catch (ValidationException $e) {
            return response()->json(['errors' => $e->errors()], 422);
        } catch (\Throwable $e) {
            return response()->json([
                'message' => 'خطا در تایید تولید',
                'errors' => [
                    $e->getMessage()
                ]
            ], 422);
        }
    }

    public function summary(Request $request): JsonResponse
    {
        $this->validateSummaryRequest($request);

        $results = $this->getSummaryData($request, groupByUser: false, paginate: true);

        return response()->json($results);
    }

    public function userSummary(Request $request): JsonResponse
    {
        $this->validateSummaryRequest($request);

        $results = $this->getSummaryData($request, groupByUser: true, paginate: true);

        return response()->json($results);
    }

    public function summaryExport(Request $request)
    {

        $this->validateSummaryRequest($request);

        $data = $this->getSummaryData($request, groupByUser: false, paginate: false);

        if ($data->isEmpty()) {
            return response()->json([
                'داده‌ای یافت نشد.'
            ], Response::HTTP_BAD_REQUEST);
        }

        return Excel::download(
            new ProductionSummaryExport($data),
            "گزارش-تولید-" . now()->format('Y-m-d') . ".xlsx"
        );
    }

    public function userSummaryExport(Request $request)
    {
        $this->validateSummaryRequest($request);

        $data = $this->getSummaryData($request, groupByUser: true, paginate: false);

        if ($data->isEmpty()) {
            return response()->json([
                'message' => 'داده‌ای یافت نشد.'
            ], Response::HTTP_BAD_REQUEST);
        }

        return Excel::download(
            new UserProductionSummaryExport($data),
            "گزارش-تولید-کاربری-" . now()->format('Y-m-d') . ".xlsx"
        );
    }

    private function validateSummaryRequest(Request $request): void
    {
        $request->validate([
            'role' => 'nullable|string|exists:roles,name',
            'user_id' => 'nullable|exists:users,id',
            'color_id' => 'nullable|exists:colors,id',
            'fabric_id' => 'nullable|exists:fabrics,id',
            'product_part_id' => 'nullable|exists:product_parts,id',
            'production_date_from' => 'nullable|date_format:Y-m-d',
            'production_date_to' => 'nullable|date_format:Y-m-d',
        ], [
            'role.exists' => 'نقش مورد نظر یافت نشد.',
            'user_id.exists' => 'کاربر مورد نظر یافت نشد.',
            'color_id.exists' => 'رنگ مورد نظر یافت نشد.',
            'fabric_id.exists' => 'پارچه مورد نظر یافت نشد.',
            'product_part_id.exists' => 'زیرمحصول مورد نظر یافت نشد.',
            'production_date_from.date_format' => 'فرمت تاریخ شروع نامعتبر است.',
            'production_date_to.date_format' => 'فرمت تاریخ پایان نامعتبر است.',
        ]);

        $dateFrom = $request->input('production_date_from');
        $dateTo = $request->input('production_date_to');

        if ($dateFrom && $dateTo && $dateFrom > $dateTo) {
            throw ValidationException::withMessages([
                'production_date_from' => ['تاریخ شروع باید کوچکتر یا مساوی تاریخ پایان باشد.'],
                'production_date_to' => ['تاریخ پایان باید بزرگتر یا مساوی تاریخ شروع باشد.']
            ]);
        }
    }

    private function getSummaryData(Request $request, bool $groupByUser = false, bool $paginate = false)
    {
        $query = Production::query()->summaryQuery(
            roleName: $request->input('role'),
            dateFrom: $request->input('production_date_from'),
            dateTo: $request->input('production_date_to'),
            productPartId: $request->input('product_part_id'),
            colorId: $request->input('color_id'),
            userId: $request->input('user_id'),
            fabricId: $request->input('fabric_id'),
            groupByUser: $groupByUser
        );

        if ($paginate) {
            $perPage = $request->input('per_page', 15);
            return $query->paginate($perPage);
        }

        return $query->get();
    }
}
