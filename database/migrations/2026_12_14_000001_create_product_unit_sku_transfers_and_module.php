<?php

use App\Support\ModuleAccessCatalog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('product_unit_sku_transfers')) {
            Schema::create('product_unit_sku_transfers', function (Blueprint $table) {
                $table->id();
                $table->foreignId('product_unit_id')->constrained('product_units')->cascadeOnDelete();
                $table->foreignId('from_product_id')->constrained('products')->restrictOnDelete();
                $table->foreignId('to_product_id')->constrained('products')->restrictOnDelete();
                $table->string('from_sku', 191);
                $table->string('to_sku', 191);
                $table->string('serial_number', 191);
                $table->string('location_type', 20)->nullable();
                $table->unsignedBigInteger('location_id')->nullable();
                $table->text('reason');
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('transferred_at');
                $table->timestamps();

                $table->index(['product_unit_id', 'transferred_at']);
                $table->index(['from_product_id', 'to_product_id']);
            });
        }

        ModuleAccessCatalog::syncModules();
    }

    public function down(): void
    {
        Schema::dropIfExists('product_unit_sku_transfers');
    }
};
