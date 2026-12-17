<?php

namespace App\Services\Production;

use App\Models\Production;
use App\Models\ProductionRequirementConsumption;
use App\Models\Color;
use App\Models\Fabric;
use App\Models\Inventory;
use App\Models\InventoryItem;
use App\Enums\InventoryType;
use Illuminate\Validation\ValidationException;

class ProductionRequirementService
{
    public const TYPE_PRODUCT_PART = 'product_part';

    public const TYPE_PRODUCT = 'product';

    /**
     * لیست نیازمندی‌های یک گزارش تولید همراه با مقدار پیش‌فرض و مقدار واقعی ثبت‌شده
     *
     * @return array<int, array<string, mixed>>
     */
    public function resolveRequirements(Production $production): array
    {
        $production->loadMissing(['productPart.requirements', 'product.requirements']);

        $rows = [];

        if ($production->product_part_id && $production->productPart) {
            $multiplier = (float) $production->bunch_count * (float) $production->productPart->count_per_bunch;

            foreach ($production->productPart->requirements as $requirement) {
                $rows[] = $this->buildRow(
                    $production,
                    self::TYPE_PRODUCT_PART,
                    (int) $requirement->id,
                    $requirement->required_item_id,
                    $this->normalizeTypeName($requirement->required_item_type),
                    (float) $requirement->quantity,
                    $requirement->unit,
                    $multiplier
                );
            }
        }

        if ($production->product_id && $production->product) {
            $multiplier = (float) $production->bunch_count;

            foreach ($production->product->requirements as $requirement) {
                $rows[] = $this->buildRow(
                    $production,
                    self::TYPE_PRODUCT,
                    (int) $requirement->id,
                    $requirement->required_item_id,
                    $this->normalizeTypeName($requirement->required_item_type),
                    (float) $requirement->quantity,
                    $requirement->unit,
                    $multiplier
                );
            }
        }

        return $rows;
    }

    /**
     * ثبت مقادیر واقعی مصرف‌شده برای هر نیازمندی
     *
     * @param array<int, array<string, mixed>> $items
     */
    public function syncConsumptions(Production $production, array $items): void
    {
        $requirements = $this->resolveRequirements($production);
        $index = [];

        foreach ($requirements as $row) {
            $index[$row['requirement_type'] . ':' . $row['requirement_id']] = $row;
        }

        $provided = [];
        $errors = [];

        foreach ($items as $key => $item) {
            if (!is_array($item)) {
                continue;
            }

            $type = $item['requirement_type'] ?? null;
            $requirementId = $item['requirement_id'] ?? null;
            $quantity = $item['actual_quantity'] ?? null;

            if (!in_array($type, [self::TYPE_PRODUCT_PART, self::TYPE_PRODUCT], true)) {
                $errors['requirements.' . $key . '.requirement_type'][] = 'نوع نیازمندی معتبر نیست.';
                continue;
            }

            if ($requirementId === null || $requirementId === '') {
                $errors['requirements.' . $key . '.requirement_id'][] = 'شناسه نیازمندی الزامی است.';
                continue;
            }

            $mapKey = $type . ':' . (int) $requirementId;

            if (!isset($index[$mapKey])) {
                $errors['requirements.' . $key . '.requirement_id'][] = 'این نیازمندی به گزارش تولید مربوط نیست.';
                continue;
            }

            if ($quantity === null || $quantity === '' || !is_numeric($quantity)) {
                $errors['requirements.' . $key . '.actual_quantity'][] = 'مقدار مصرف‌شده باید عدد باشد.';
                continue;
            }

            if ((float) $quantity < 0) {
                $errors['requirements.' . $key . '.actual_quantity'][] = 'مقدار مصرف‌شده نمی‌تواند منفی باشد.';
                continue;
            }

            $provided[$mapKey] = round((float) $quantity, 4);
        }

        if (!empty($errors)) {
            throw ValidationException::withMessages($errors);
        }

        foreach ($requirements as $row) {
            $mapKey = $row['requirement_type'] . ':' . $row['requirement_id'];

            ProductionRequirementConsumption::updateOrCreate(
                [
                    'production_id' => $production->id,
                    'requirement_type' => $row['requirement_type'],
                    'requirement_id' => $row['requirement_id'],
                ],
                [
                    'required_item_id' => $row['required_item_id'],
                    'required_item_type' => $row['required_item_type'],
                    'default_quantity' => $row['default_quantity'],
                    'actual_quantity' => $provided[$mapKey] ?? $row['default_quantity'],
                    'unit' => $row['unit'],
                ]
            );
        }
    }

    private function buildRow(
        Production $production,
        string $type,
        int $requirementId,
        int $requiredItemId,
        string $requiredItemType,
        float $perUnitQuantity,
        ?string $unit,
        float $multiplier
    ): array {
        $defaultQuantity = round($perUnitQuantity * $multiplier, 4);

        $existing = ProductionRequirementConsumption::where('production_id', $production->id)
            ->where('requirement_type', $type)
            ->where('requirement_id', $requirementId)
            ->first();

        // برای زیرمحصول، رنگ و پارچه از آیتم موجود در انبار برشکاری بگیریم
        $colorId = null;
        $fabricId = null;
        $colorHex = null;
        $fabricName = null;
        if ($requiredItemType === ProductPart::class) {
            $cuttingWarehouse = Inventory::where('type', InventoryType::PetalPressOperator->value)->first();
            if ($cuttingWarehouse) {
                $existingItem = InventoryItem::where([
                    ['inventory_id', $cuttingWarehouse->id],
                    ['item_id', $requiredItemId],
                    ['item_type', $requiredItemType],
                ])->first();

                if ($existingItem) {
                    $colorId = $existingItem->color_id;
                    $fabricId = $existingItem->fabric_id;
                    if ($colorId) {
                        $color = Color::find($colorId);
                        $colorHex = $color?->color_hex;
                    }
                    if ($fabricId) {
                        $fabric = Fabric::find($fabricId);
                        $fabricName = $fabric?->name;
                    }
                }
            }
        } else {
            // برای سایر موارد، رنگ از گزارش تولید
            $colorId = $production->color_id;
            $fabricId = $production->fabric_id;
            if ($colorId) {
                $color = Color::find($colorId);
                $colorHex = $color?->color_hex;
            }
            if ($fabricId) {
                $fabric = Fabric::find($fabricId);
                $fabricName = $fabric?->name;
            }
        }

        return [
            'requirement_type' => $type,
            'requirement_id' => $requirementId,
            'required_item_id' => $requiredItemId,
            'required_item_type' => $requiredItemType,
            'required_item_name' => $this->resolveItemName($requiredItemId, $requiredItemType),
            'unit' => $unit,
            'per_unit_quantity' => round($perUnitQuantity, 4),
            'default_quantity' => $defaultQuantity,
            'actual_quantity' => $existing ? (float) $existing->actual_quantity : $defaultQuantity,
            'color_id' => $colorId,
            'fabric_id' => $fabricId,
            'color_hex' => $colorHex,
            'fabric_name' => $fabricName,
        ];
    }

    private function normalizeTypeName($type): string
    {
        if ($type instanceof \BackedEnum) {
            return (string) $type->value;
        }

        return (string) $type;
    }

    private function resolveItemName(int $requiredItemId, string $requiredItemType): string
    {
        $model = match ($requiredItemType) {
            'App\Models\ProductPart' => \App\Models\ProductPart::find($requiredItemId),
            'App\Models\RawMaterial' => \App\Models\RawMaterial::find($requiredItemId),
            'App\Models\Fabric' => \App\Models\Fabric::find($requiredItemId),
            'App\Models\Color' => \App\Models\Color::find($requiredItemId),
            default => null,
        };

        if ($model) {
            return (string) ($model->name ?? $model->title ?? $requiredItemType);
        }

        return $requiredItemType;
    }
}