<?php

namespace App\Services\Production;

use App\Models\InventoryCount;
use App\Models\InventoryItem;
use App\Services\Inventory\InventoryCountFinalizeService;
use Throwable;
use App\Models\User;
use App\Models\Color;
use App\Models\Fabric;
use App\Models\Inventory;
use App\Models\Production;
use App\Models\ProductionRequirementConsumption;
use App\Models\ProductPart;
use App\Enums\UserRoleType;
use App\Enums\InventoryType;
use App\Enums\ProductionType;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\DB;
use App\Services\Transfer\TransferCreationService;
use App\Services\Transfer\TransferInventoryResolver;
use App\Services\Transfer\TransferApprovalService;
use App\Services\Transfer\TransferValidationService;

class ProductionApproveService
{
    private TransferCreationService $transferCreationService;
    private TransferValidationService $transferValidationService;
    private TransferApprovalService $transferApprovalService;
    private InventoryCountFinalizeService $inventoryCountFinalizeService;
    private ProductionRequirementService $productionRequirementService;
    private TransferInventoryResolver $transferInventoryResolver;

    public function __construct(
        TransferCreationService $transferCreationService,
        TransferValidationService $transferValidationService,
        TransferApprovalService $transferApprovalService,
        InventoryCountFinalizeService $inventoryCountFinalizeService,
        ProductionRequirementService $productionRequirementService,
        TransferInventoryResolver $transferInventoryResolver,
    ) {
        $this->transferCreationService = $transferCreationService;
        $this->transferValidationService = $transferValidationService;
        $this->transferApprovalService = $transferApprovalService;
        $this->inventoryCountFinalizeService = $inventoryCountFinalizeService;
        $this->productionRequirementService = $productionRequirementService;
        $this->transferInventoryResolver = $transferInventoryResolver;
    }

    /**
     * @throws Throwable
     * @throws ValidationException
     */
    public function approve(Production $production, User $approver, array $requirements = []): void
    {
        DB::transaction(function () use ($production, $approver, $requirements) {
            // فقط اگر تولید قبلاً تأیید نشده باشه
            if ($production->approved_at) {
                throw ValidationException::withMessages([
                    'approve_error' => ['این تولید قبلاً تأیید شده است.']
                ]);
            }

            // ثبت مقدار واقعی مصرف‌شده برای هر نیازمندی (پیش‌فرض = مقدار ثبت‌شده در اطلاعات پایه)
            $this->productionRequirementService->syncConsumptions($production, $requirements);

            // ابتدا حواله‌ها را می‌سازیم (بدون ثبت) تا موجودی انبار مبدأ بررسی شود
            $transfers = $this->buildTransfersForProduction($production, $approver);

            // اگر موجودی هر انبار مبدأ کافی نباشد، تایید انجام نمی‌شود و هیچ حواله‌ای ثبت نمی‌گردد
            $this->validateTransfersAvailability($transfers);

            // تأیید تولید
            $production->update([
                'approved_by' => $approver->id,
                'approved_at' => now()
            ]);

            // ایجاد حواله‌های مواد اولیه مصرف‌شده و محصول/زیرمحصول تولیدشده
            foreach ($transfers as $transferData) {
                $this->createAndApproveTransfer($transferData, $approver);
            }
        });
    }

    /**
     * ساخت فهرست حواله‌های مربوط به یک گزارش تولید بر اساس مقادیر واقعی ثبت‌شده
     *
     * @return array<int, array<string, mixed>>
     */
    private function buildTransfersForProduction(Production $production, User $approver): array
    {
        $production->loadMissing(['productPart', 'product']);

        $transfers = [];

        $consumptionTransfers = $this->buildConsumptionTransfer($production, $approver);
        $transfers = array_merge($transfers, $consumptionTransfers);

        $productionTransfer = $this->buildProductionTransfer($production, $approver);
        if ($productionTransfer) {
            $transfers[] = $productionTransfer;
        }

        return $transfers;
    }

    /**
     * بررسی دسترسی و موجودی کافی انبارهای مبدأ/مقصد پیش از ثبت هرگونه تغییر
     *
     * @param array<int, array<string, mixed>> $transfers
     * @throws ValidationException
     */
    private function validateTransfersAvailability(array $transfers): void
    {
        foreach ($transfers as $transferData) {
            $fromInventoryId = $transferData['from_inventory_id'] ?? null;
            $toInventoryId = $transferData['to_inventory_id'] ?? null;

            if ($fromInventoryId) {
                $fromInventory = Inventory::find($fromInventoryId);

                if ($fromInventory) {
                    $this->transferValidationService->validateInventoryAccess($fromInventory);
                    $this->transferValidationService->validateInventoryAvailability(
                        $transferData['items'] ?? [],
                        $fromInventory
                    );
                }
            }

            if ($toInventoryId) {
                $toInventory = Inventory::find($toInventoryId);

                if ($toInventory) {
                    $this->transferValidationService->validateInventoryAccess($toInventory);
                }
            }
        }
    }

    /**
     * Around consumption transfer(s). انبار مبدأ بر اساس نوع آیتم:
     * - نیازمندی‌های زیرمحصول (ProductPart) از انبار دسته برشکاری (Petal Press Operator)
     * - نیازمندی‌های مواد اولیه از انبار مرکزی (Central Warehouse)
     *
     * @return array<int, array<string, mixed>>
     */
    private function buildConsumptionTransfer(Production $production, User $approver): array
    {
        $consumptions = ProductionRequirementConsumption::where('production_id', $production->id)->get();

        if ($consumptions->isEmpty()) {
            return [];
        }

        $centralWarehouse = $this->getOrCreateInventoryByType(InventoryType::CentralWarehouse);
        $cuttingWarehouse = $this->getOrCreateInventoryByType(InventoryType::PetalPressOperator);

        $grouped = [
            $centralWarehouse->id => [],
            $cuttingWarehouse->id => [],
        ];

        foreach ($consumptions as $consumption) {
            $colorId = null;
            $fabricId = null;

            if ($consumption->required_item_type === ProductPart::class) {
                // زیرمحصول: رنگ و پارچه را از آیتم ذخیره‌شده در انبار برشکاری بگیریم (تطبیق دقیق)
                $existingItem = InventoryItem::where([
                    ['inventory_id', $cuttingWarehouse->id],
                    ['item_id', $consumption->required_item_id],
                    ['item_type', $consumption->required_item_type],
                ])->first();

                if ($existingItem) {
                    $colorId = $existingItem->color_id;
                    $fabricId = $existingItem->fabric_id;
                }
            } else {
                // مواد اولیه: رنگ از گزارش تولید
                $colorId = in_array($consumption->required_item_type, [Product::class], true)
                    ? $production->color_id
                    : null;
            }

            $item = [
                'item_id' => $consumption->required_item_id,
                'item_type' => $consumption->required_item_type,
                'color_id' => $colorId,
                'fabric_id' => $fabricId,
                'quantity' => (float) $consumption->actual_quantity,
                'notes' => "مصرف واقعی برای تولید " . ($production->productPart->name ?? $production->product->name ?? ''),
            ];

            // زیرمحصول از انبار دسته برشکاری، بقیه از انبار مرکزی
            $sourceInventoryId = $consumption->required_item_type === ProductPart::class
                ? $cuttingWarehouse->id
                : $centralWarehouse->id;

            $grouped[$sourceInventoryId][] = $item;
        }

        $transfers = [];

        foreach ($grouped as $fromInventoryId => $items) {
            if (empty($items)) {
                continue;
            }

            $transfers[] = [
                'from_user_id' => $production->user_id,
                'to_user_id' => $approver->id,
                'from_inventory_id' => $fromInventoryId,
                'to_inventory_id' => null,
                'transfer_date' => $production->production_date,
                'description' => "حواله خودکار: خروج مواد اولیه مصرف‌شده توسط {$production->user->firstname} {$production->user->lastname}",
                'items' => $items
            ];
        }

        return $transfers;
    }

    /**
     * حواله ورود محصول/زیرمحصول تولیدشده به انبار مرحله تولید
     *
     * @return array<string, mixed>|null
     */
    private function buildProductionTransfer(Production $production, User $approver): ?array
    {
        $type = $production->type;
        $producedQuantity = (float) $production->bunch_count;

        if ($type === ProductionType::Cutting->value) {
            $productPart = $production->productPart;

            if (!$productPart) {
                return null;
            }

            $toInventory = $this->getOrCreateInventoryByType(InventoryType::PetalPressOperator);

            return [
                'from_user_id' => $approver->id,
                'to_user_id' => $approver->id,
                'from_inventory_id' => null,
                'to_inventory_id' => $toInventory->id,
                'transfer_date' => $production->production_date,
                'description' => "حواله خودکار: تولید پرس گلبرگ توسط {$production->user->firstname} {$production->user->lastname}",
                'items' => [[
                    'item_id' => $productPart->id,
                    'item_type' => ProductPart::class,
                    'color_id' => $production->color_id,
                    'quantity' => $producedQuantity * (float) $productPart->count_per_bunch,
                    'notes' => "تولید {$productPart->name}"
                ]]
            ];
        }

        if ($type === ProductionType::Coloring->value) {
            $fromInventory = $this->getOrCreateInventoryByType(InventoryType::PetalPressOperator);
            $toInventory = $this->getOrCreateInventoryByType(InventoryType::ColoringWorker);

            return $this->buildPartStageTransfer($production, $approver, $fromInventory, $toInventory, 'رنگ‌آمیزی');
        }

        if ($type === ProductionType::Molding->value) {
            $fromInventory = $this->getOrCreateInventoryByType(InventoryType::ColoringWorker);
            $toInventory = $this->getOrCreateInventoryByType(InventoryType::MoldingWorker);

            return $this->buildPartStageTransfer($production, $approver, $fromInventory, $toInventory, 'اتوکاری');
        }

        if ($type === ProductionType::Assembling->value) {
            $product = $production->product;

            if (!$product) {
                return null;
            }

            $toInventory = $this->getOrCreateInventoryByType(InventoryType::CentralWarehouse);

            return [
                'from_user_id' => null,
                'to_user_id' => null,
                'from_inventory_id' => null,
                'to_inventory_id' => $toInventory->id,
                'transfer_date' => $production->production_date,
                'description' => "حواله خودکار: مونتاژ محصول توسط {$production->user->firstname} {$production->user->lastname}",
                'items' => [[
                    'item_id' => $product->id,
                    'item_type' => \App\Models\Product::class,
                    'color_id' => $production->color_id,
                    'quantity' => $producedQuantity,
                    'notes' => "تولید {$product->name}"
                ]]
            ];
        }

        return null;
    }

    /**
     * حواله انتقال زیرمحصول بین مراحل رنگ و اتو
     *
     * @return array<string, mixed>|null
     */
    private function buildPartStageTransfer(
        Production $production,
        User $approver,
        Inventory $fromInventory,
        Inventory $toInventory,
        string $stageLabel
    ): ?array {
        $productPart = $production->productPart;

        if (!$productPart) {
            return null;
        }

        return [
            'from_user_id' => $approver->id,
            'to_user_id' => $approver->id,
            'from_inventory_id' => $fromInventory->id,
            'to_inventory_id' => $toInventory->id,
            'transfer_date' => $production->production_date,
            'description' => "حواله خودکار: تولید {$stageLabel} توسط {$production->user->firstname} {$production->user->lastname}",
            'items' => [[
                'item_id' => $productPart->id,
                'item_type' => ProductPart::class,
                'color_id' => $production->color_id,
                'quantity' => (float) $production->bunch_count,
                'notes' => "برای {$stageLabel} - {$productPart->name}"
            ]]
        ];
    }

    /**
     * @throws ValidationException
     */
    private function validatePetalPressOperatorRequirements(Production $production): void
    {
        $fromInventory = $this->getOrCreateInventoryByType(InventoryType::CentralWarehouse);

        $productPart = $production->productPart;


        foreach ($productPart->requirements as $requirement) {
            $requiredQuantity = $production->bunch_count * $productPart->count_per_bunch * $requirement->quantity;

            $itemData = [
                'item_id' => $requirement->required_item_id,
                'item_type' => $requirement->required_item_type,
                'color_id' => null,
                'quantity' => $requiredQuantity
            ];

            $this->transferValidationService->validateInventoryAvailability([$itemData], $fromInventory);
        }
    }

    /**
     * @throws ValidationException
     */
    private function createTransferForPetalPressOperator(Production $production, User $approver): void
    {
        $fromInventory = $this->getOrCreateInventoryByType(InventoryType::CentralWarehouse);
        $toInventory = $this->getOrCreateInventoryByType(InventoryType::PetalPressOperator);

        $this->transferValidationService->validateInventoryAccess($fromInventory);
        $this->transferValidationService->validateInventoryAccess($toInventory);

        $productPart = $production->productPart;

        // فقط نیازمندی‌های مرتبط با رنگ یا پارچه تولید
        $relevantRequirement = $productPart->requirements->first(function ($requirement) use ($production) {

            // اگر تولید پارچه دارد
            if ($production->fabric_id) {
                return $requirement->required_item_type === Fabric::class
                    && (int) $requirement->required_item_id === (int) $production->fabric_id;
            }

            // اگر تولید رنگ دارد
            if ($production->color_id) {
                return $requirement->required_item_type === Color::class
                    && (int) $requirement->required_item_id === (int) $production->color_id;
            }

            return false;
//
//            if ($production->fabric_id && $production->color_id) {
//                return $requirement->color_id === $production->color_id &&
//                    $requirement->fabric_id === $production->fabric_id;
//            }
//
//            if ($production->color_id) {
//                return $requirement->color_id === $production->color_id;
//            }
//
//            if ($production->fabric_id) {
//                return $requirement->fabric_id === $production->fabric_id;
//            }
//
//            return !$requirement->color_id && !$requirement->fabric_id;
        });

        $transferItem = null;


        if ($relevantRequirement) {
            $requiredQuantity = $production->bunch_count * $productPart->count_per_bunch * $relevantRequirement->quantity;
            $transferItem = [
                'item_id' => $relevantRequirement->required_item_id,
                'item_type' => $relevantRequirement->required_item_type,
                'color_id' => $relevantRequirement->color_id,
                'fabric_id' => $relevantRequirement->fabric_id,
                'quantity' => $requiredQuantity,
                'notes' => "برای تولید {$productPart->name}"
            ];

            // انتقال نیازمندی های تولید به انبار پرس گلبرگ
            $this->createAndApproveTransfer([
                'from_user_id' => null,
                'to_user_id' => $production->user_id,
                'from_inventory_id' => $fromInventory->id,
                'to_inventory_id' => $toInventory->id,
                'transfer_date' => $production->production_date,
                'description' => "حواله خودکار: تولید پرس گلبرگ توسط {$production->user->firstname} {$production->user->lastname}",
                'items' => [$transferItem]
            ], $approver);
        }

        // انبارگردانی: تبدیل نیازمندی به زیرمحصول
        $count = InventoryCount::create([
            'inventory_id' => $toInventory->id,
            'count_date' => now(),
            'counter_user_id' => $approver->id,
            'notes' => "انبارگردانی سیستمی: تولید {$productPart->name} از نیازمندی‌ها",
        ]);

        if ($transferItem) {
            // ثبت تغییرات نیازمندی‌ها (کاهش)
            $inventoryItem = InventoryItem::where([
                ['inventory_id', $toInventory->id],
                ['item_id', $transferItem['item_id']],
                ['item_type', $transferItem['item_type']],
                ['color_id', $transferItem['color_id']],
                ['fabric_id', $transferItem['fabric_id']],
            ])->first();

            $systemQuantity = $inventoryItem?->quantity ?? 0;
            $actualQuantity = $systemQuantity - $transferItem['quantity']; // کاهش نیازمندی
            $difference = -$transferItem['quantity'];

            $count->items()->create([
                'item_id' => $transferItem['item_id'],
                'item_type' => $transferItem['item_type'],
                'color_id' => $transferItem['color_id'],
                'fabric_id' => $transferItem['fabric_id'],
                'system_quantity' => $systemQuantity,
                'actual_quantity' => $actualQuantity,
                'difference' => $difference
            ]);
        }

        // ثبت تغییرات زیرمحصول (افزایش)
        $inventoryItem = InventoryItem::where([
            ['inventory_id', $toInventory->id],
            ['item_id', $productPart->id],
            ['item_type', 'App\Models\ProductPart'],
            ['fabric_id', $production->fabric_id],
            ['color_id', $production->color_id]
        ])->first();

        $systemQuantity = $inventoryItem?->quantity ?? 0;
        $producedQuantity = $production->bunch_count * $productPart->count_per_bunch; // تعداد گلبرگ
        $actualQuantity = $systemQuantity + $producedQuantity; // افزایش زیرمحصول
        $difference = $producedQuantity;

        $count->items()->create([
            'item_id' => $productPart->id,
            'item_type' => 'App\Models\ProductPart',
            'fabric_id' => $production->fabric_id,
            'color_id' => $production->color_id,
            'system_quantity' => $systemQuantity,
            'actual_quantity' => $actualQuantity,
            'difference' => $difference
        ]);

        $this->inventoryCountFinalizeService->finalize($count, true);
    }

    /**
     * @throws ValidationException
     */
    private function createTransferForColoringWorker(Production $production, User $approver): void
    {
        $fromInventory = $this->getOrCreateInventoryByType(InventoryType::PetalPressOperator);
        $toInventory = $this->getOrCreateInventoryByType(InventoryType::ColoringWorker);

        $this->transferValidationService->validateInventoryAccess($fromInventory);
        $this->transferValidationService->validateInventoryAccess($toInventory);

        $transferItem = [
            'item_id' => $production->product_part_id,
            'item_type' => 'App\Models\ProductPart',
            'color_id' => null,
            'quantity' => $production->bunch_count,
            'notes' => "برای رنگ‌آمیزی با رنگ {$production->color->name}"
        ];

        $this->createAndApproveTransfer([
            'from_user_id' => $production->user_id,
            'to_user_id' => null,
            'from_inventory_id' => $fromInventory->id,
            'to_inventory_id' => $toInventory->id,
            'transfer_date' => $production->production_date,
            'description' => "حواله خودکار: تولید رنگکاری توسط {$production->user->firstname} {$production->user->lastname}",
            'items' => [$transferItem]
        ], $approver);
    }

    /**
     * @throws ValidationException
     */
    private function createTransferForMoldingWorker(Production $production, User $approver): void
    {
        $fromInventory = $this->getOrCreateInventoryByType(InventoryType::ColoringWorker);
        $toInventory = $this->getOrCreateInventoryByType(InventoryType::MoldingWorker);

        $this->transferValidationService->validateInventoryAccess($fromInventory);
        $this->transferValidationService->validateInventoryAccess($toInventory);

        $transferItem = [
            'item_id' => $production->product_part_id,
            'item_type' => 'App\Models\ProductPart',
            'color_id' => $production->color_id,
            'quantity' => $production->bunch_count,
            'notes' => "برای اتو زدن"
        ];

        $this->createAndApproveTransfer([
            'from_user_id' => $production->user_id,
            'to_user_id' => null,
            'from_inventory_id' => $fromInventory->id,
            'to_inventory_id' => $toInventory->id,
            'transfer_date' => $production->production_date,
            'description' => "حواله خودکار: تولید اتوکاری توسط {$production->user->firstname} {$production->user->lastname}",
            'items' => [$transferItem]
        ], $approver);
    }

    private function createAndApproveTransfer (array $data, User $approver)
    {
        $transfer = $this->transferCreationService->create($data);
        $this->transferApprovalService->approve($transfer, $approver);
    }

    private function getOrCreateInventoryByType(InventoryType $type): Inventory
    {
        return Inventory::firstOrCreate(
            ['type' => $type->value],
            [
                'name' => $type->label(),
                'description' => "انبار عمومی - {$type->label()}",
                'user_id' => null
            ]
        );
    }
}
