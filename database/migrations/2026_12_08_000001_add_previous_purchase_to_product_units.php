<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('product_units') || Schema::hasColumn('product_units', 'previous_purchase_id')) {
            return;
        }

        Schema::table('product_units', function (Blueprint $table) {
            $table->foreignId('previous_purchase_id')->nullable()->after('purchase_detail_id')->constrained('purchases')->nullOnDelete();
            $table->foreignId('previous_purchase_detail_id')->nullable()->after('previous_purchase_id')->constrained('purchase_details')->nullOnDelete();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('product_units', 'previous_purchase_id')) {
            return;
        }

        Schema::table('product_units', function (Blueprint $table) {
            $table->dropConstrainedForeignId('previous_purchase_detail_id');
            $table->dropConstrainedForeignId('previous_purchase_id');
        });
    }
};
