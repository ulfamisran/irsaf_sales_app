<?php

use App\Support\ModuleAccessCatalog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('product_unit_returns')) {
            Schema::create('product_unit_returns', function (Blueprint $table) {
                $table->id();
                $table->foreignId('product_unit_id')->constrained('product_units')->cascadeOnDelete();
                $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
                $table->foreignId('purchase_id')->nullable()->constrained('purchases')->nullOnDelete();
                $table->foreignId('purchase_detail_id')->nullable()->constrained('purchase_details')->nullOnDelete();
                $table->string('serial_number', 191);
                $table->string('sku', 191)->nullable();
                $table->string('from_status', 30);
                $table->string('to_status', 30);
                $table->string('location_type', 20)->nullable();
                $table->unsignedBigInteger('location_id')->nullable();
                $table->text('reason');
                $table->boolean('has_fund_return')->default(false);
                $table->decimal('fund_amount', 15, 2)->nullable();
                $table->foreignId('payment_method_id')->nullable()->constrained('payment_methods')->nullOnDelete();
                $table->foreignId('cash_flow_id')->nullable()->constrained('cash_flows')->nullOnDelete();
                $table->date('return_date');
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('returned_at');
                $table->timestamps();

                $table->index(['product_unit_id', 'returned_at']);
                $table->index(['return_date']);
            });
        }

        ModuleAccessCatalog::syncModules();
    }

    public function down(): void
    {
        Schema::dropIfExists('product_unit_returns');
    }
};
