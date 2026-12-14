<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('product_unit_returns')) {
            return;
        }

        Schema::table('product_unit_returns', function (Blueprint $table) {
            if (! Schema::hasColumn('product_unit_returns', 'status')) {
                $table->string('status', 30)->default('completed')->after('awaits_replacement');
            }
            if (! Schema::hasColumn('product_unit_returns', 'replacement_unit_id')) {
                $table->foreignId('replacement_unit_id')->nullable()->after('product_unit_id')->constrained('product_units')->nullOnDelete();
            }
            if (! Schema::hasColumn('product_unit_returns', 'replacement_serial_number')) {
                $table->string('replacement_serial_number', 191)->nullable()->after('replacement_unit_id');
            }
            if (! Schema::hasColumn('product_unit_returns', 'replacement_received_at')) {
                $table->timestamp('replacement_received_at')->nullable()->after('returned_at');
            }
            if (! Schema::hasColumn('product_unit_returns', 'replacement_received_by')) {
                $table->foreignId('replacement_received_by')->nullable()->after('replacement_received_at')->constrained('users')->nullOnDelete();
            }
        });

        // Data lama: tanpa penggantian = selesai; menunggu penggantian tanpa unit = waiting.
        if (Schema::hasColumn('product_unit_returns', 'status')) {
            DB::table('product_unit_returns')
                ->where('awaits_replacement', true)
                ->whereNull('replacement_unit_id')
                ->whereNull('cancelled_at')
                ->update(['status' => 'waiting']);

            DB::table('product_unit_returns')
                ->where(function ($q) {
                    $q->where('awaits_replacement', false)
                        ->orWhereNotNull('replacement_unit_id')
                        ->orWhereNotNull('cancelled_at');
                })
                ->update(['status' => 'completed']);
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('product_unit_returns')) {
            return;
        }

        Schema::table('product_unit_returns', function (Blueprint $table) {
            if (Schema::hasColumn('product_unit_returns', 'replacement_received_by')) {
                $table->dropConstrainedForeignId('replacement_received_by');
            }
            if (Schema::hasColumn('product_unit_returns', 'replacement_received_at')) {
                $table->dropColumn('replacement_received_at');
            }
            if (Schema::hasColumn('product_unit_returns', 'replacement_serial_number')) {
                $table->dropColumn('replacement_serial_number');
            }
            if (Schema::hasColumn('product_unit_returns', 'replacement_unit_id')) {
                $table->dropConstrainedForeignId('replacement_unit_id');
            }
            if (Schema::hasColumn('product_unit_returns', 'status')) {
                $table->dropColumn('status');
            }
        });
    }
};
