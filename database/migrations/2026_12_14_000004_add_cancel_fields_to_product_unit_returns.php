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
            if (! Schema::hasColumn('product_unit_returns', 'cancelled_at')) {
                $table->timestamp('cancelled_at')->nullable()->after('notes');
            }
            if (! Schema::hasColumn('product_unit_returns', 'cancel_user_id')) {
                $table->foreignId('cancel_user_id')->nullable()->after('cancelled_at')->constrained('users')->nullOnDelete();
            }
            if (! Schema::hasColumn('product_unit_returns', 'cancel_reason')) {
                $table->string('cancel_reason', 500)->nullable()->after('cancel_user_id');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('product_unit_returns')) {
            return;
        }

        Schema::table('product_unit_returns', function (Blueprint $table) {
            if (Schema::hasColumn('product_unit_returns', 'cancel_user_id')) {
                $table->dropConstrainedForeignId('cancel_user_id');
            }
            if (Schema::hasColumn('product_unit_returns', 'cancel_reason')) {
                $table->dropColumn('cancel_reason');
            }
            if (Schema::hasColumn('product_unit_returns', 'cancelled_at')) {
                $table->dropColumn('cancelled_at');
            }
        });
    }
};
