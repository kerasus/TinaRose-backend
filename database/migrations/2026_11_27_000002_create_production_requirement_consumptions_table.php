<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('production_requirement_consumptions', function (Blueprint $table) {
            $table->id();

            $table->foreignId('production_id')
                ->constrained('productions')
                ->cascadeOnDelete();

            // نوع نیازمندی: product_part (زیر محصول) یا product (محصول)
            $table->string('requirement_type', 32);

            // شناسه نیازمندی در جدول product_part_requirements یا product_requirements
            $table->unsignedBigInteger('requirement_id');

            // نیازمندی چند‌ریختی (مواد اولیه، پارچه، زیر محصول و ...)
            $table->unsignedBigInteger('required_item_id');
            $table->string('required_item_type');

            $table->decimal('default_quantity', 14, 4)
                ->comment('مقدار پیش‌فرض ثبت‌شده در نیازمندی‌های پایه');
            $table->decimal('actual_quantity', 14, 4)
                ->comment('مقدار واقعی مصرف‌شده که هنگام تایید ثبت می‌شود');

            $table->string('unit')->nullable();

            $table->timestamps();

            $table->unique(
                ['production_id', 'requirement_type', 'requirement_id'],
                'production_requirement_unique'
            );
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('production_requirement_consumptions');
    }
};