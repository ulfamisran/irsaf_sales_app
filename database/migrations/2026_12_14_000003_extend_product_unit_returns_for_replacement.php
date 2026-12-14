<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('product_unit_returns')) {
            return;
        }

        Schema::table('product_unit_returns', function (Blueprint $table) {
            if (! Schema::hasColumn('product_unit_returns', 'awaits_replacement')) {
                $table->boolean('awaits_replacement')->default(false)->after('reason');
            }
            if (! Schema::hasColumn('product_unit_returns', 'fund_adjustment')) {
                $table->string('fund_adjustment', 30)->default('none')->after('awaits_replacement');
            }
            if (! Schema::hasColumn('product_unit_returns', 'notes')) {
                $table->text('notes')->nullable()->after('returned_at');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('product_unit_returns')) {
            return;
        }

        Schema::table('product_unit_returns', function (Blueprint $table) {
            if (Schema::hasColumn('product_unit_returns', 'notes')) {
                $table->dropColumn('notes');
            }
            if (Schema::hasColumn('product_unit_returns', 'fund_adjustment')) {
                $table->dropColumn('fund_adjustment');
            }
            if (Schema::hasColumn('product_unit_returns', 'awaits_replacement')) {
                $table->dropColumn('awaits_replacement');
            }
        });
    }
};
