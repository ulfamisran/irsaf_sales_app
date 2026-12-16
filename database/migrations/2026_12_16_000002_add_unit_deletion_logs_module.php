<?php

use App\Support\ModuleAccessCatalog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('deleted_product_units')) {
            Schema::table('deleted_product_units', function (Blueprint $table) {
                if (! Schema::hasColumn('deleted_product_units', 'location_name')) {
                    $table->string('location_name', 191)->nullable()->after('location_id');
                }
                if (! Schema::hasColumn('deleted_product_units', 'deleted_by_name')) {
                    $table->string('deleted_by_name', 191)->nullable()->after('deleted_by');
                }
            });

            $rows = DB::table('deleted_product_units')
                ->where(function ($q) {
                    $q->whereNull('location_name')->orWhere('location_name', '');
                })
                ->get(['id', 'location_type', 'location_id', 'deleted_by']);

            foreach ($rows as $row) {
                $locationName = null;
                if ($row->location_type === 'warehouse' && $row->location_id) {
                    $name = DB::table('warehouses')->where('id', $row->location_id)->value('name');
                    $locationName = $name ? 'Gudang: '.$name : 'Gudang #'.$row->location_id;
                } elseif ($row->location_id) {
                    $name = DB::table('branches')->where('id', $row->location_id)->value('name');
                    $locationName = $name ? 'Cabang: '.$name : 'Cabang #'.$row->location_id;
                }

                $deletedByName = $row->deleted_by
                    ? DB::table('users')->where('id', $row->deleted_by)->value('name')
                    : null;

                DB::table('deleted_product_units')->where('id', $row->id)->update([
                    'location_name' => $locationName,
                    'deleted_by_name' => $deletedByName,
                ]);
            }
        }

        ModuleAccessCatalog::syncModules();
    }

    public function down(): void
    {
        if (! Schema::hasTable('deleted_product_units')) {
            return;
        }

        Schema::table('deleted_product_units', function (Blueprint $table) {
            if (Schema::hasColumn('deleted_product_units', 'location_name')) {
                $table->dropColumn('location_name');
            }
            if (Schema::hasColumn('deleted_product_units', 'deleted_by_name')) {
                $table->dropColumn('deleted_by_name');
            }
        });
    }
};
