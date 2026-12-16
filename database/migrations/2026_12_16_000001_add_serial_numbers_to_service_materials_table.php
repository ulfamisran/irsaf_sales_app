<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('service_materials') || Schema::hasColumn('service_materials', 'serial_numbers')) {
            return;
        }

        Schema::table('service_materials', function (Blueprint $table) {
            $table->text('serial_numbers')->nullable()->after('quantity');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('service_materials') || ! Schema::hasColumn('service_materials', 'serial_numbers')) {
            return;
        }

        Schema::table('service_materials', function (Blueprint $table) {
            $table->dropColumn('serial_numbers');
        });
    }
};
