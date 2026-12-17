<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // ابتدا enum گسترش داده می‌شود تا مقدار جدید در حالت strict mode قابل ثبت باشد
        if (DB::connection()->getDriverName() === 'mysql') {
            DB::statement(
                "ALTER TABLE inventories MODIFY type ENUM(
                    'petal_press_operator',
                    'fabric_cutter',
                    'coloring_worker',
                    'molding_worker',
                    'assembler',
                    'central_warehouse'
                ) NULL"
            );
        }

        DB::table('inventories')
            ->where('type', 'fabric_cutter')
            ->update(['type' => 'petal_press_operator']);

        DB::table('roles')
            ->where('name', 'FabricCutter')
            ->update(['name' => 'PetalPressOperator']);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::connection()->getDriverName() === 'mysql') {
            DB::statement(
                "ALTER TABLE inventories MODIFY type ENUM(
                    'petal_press_operator',
                    'fabric_cutter',
                    'coloring_worker',
                    'molding_worker',
                    'assembler',
                    'central_warehouse'
                ) NULL"
            );
        }

        DB::table('inventories')
            ->where('type', 'petal_press_operator')
            ->update(['type' => 'fabric_cutter']);

        DB::table('roles')
            ->where('name', 'PetalPressOperator')
            ->update(['name' => 'FabricCutter']);

        if (DB::connection()->getDriverName() === 'mysql') {
            DB::statement(
                "ALTER TABLE inventories MODIFY type ENUM(
                    'fabric_cutter',
                    'coloring_worker',
                    'molding_worker',
                    'assembler',
                    'central_warehouse'
                ) NULL"
            );
        }
    }
};