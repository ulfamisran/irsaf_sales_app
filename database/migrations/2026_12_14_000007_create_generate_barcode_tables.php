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
        if (! Schema::hasTable('barcode_label_templates')) {
            Schema::create('barcode_label_templates', function (Blueprint $table) {
                $table->id();
                $table->string('name', 100);
                $table->decimal('width_mm', 8, 2);
                $table->decimal('height_mm', 8, 2);
                $table->boolean('is_active')->default(true);
                $table->boolean('is_default')->default(false);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('serial_barcode_temps')) {
            Schema::create('serial_barcode_temps', function (Blueprint $table) {
                $table->id();
                $table->string('serial_number', 191)->unique();
                $table->string('status', 30)->default('draft'); // draft|printed|registered|cancelled
                $table->unsignedInteger('print_count')->default(0);
                $table->timestamp('last_printed_at')->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->text('notes')->nullable();
                $table->timestamps();

                $table->index(['status', 'created_at']);
            });
        }

        if (! Schema::hasTable('serial_barcode_print_batches')) {
            Schema::create('serial_barcode_print_batches', function (Blueprint $table) {
                $table->id();
                $table->string('batch_code', 40)->unique();
                $table->foreignId('template_id')->nullable()->constrained('barcode_label_templates')->nullOnDelete();
                $table->unsignedInteger('duplicates')->default(1);
                $table->unsignedInteger('serial_count')->default(0);
                $table->unsignedInteger('label_count')->default(0);
                $table->foreignId('printed_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('printed_at');
                $table->text('notes')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('serial_barcode_print_logs')) {
            Schema::create('serial_barcode_print_logs', function (Blueprint $table) {
                $table->id();
                $table->foreignId('batch_id')->constrained('serial_barcode_print_batches')->cascadeOnDelete();
                $table->foreignId('temp_id')->nullable()->constrained('serial_barcode_temps')->nullOnDelete();
                $table->string('serial_number', 191);
                $table->unsignedInteger('copies')->default(1);
                $table->foreignId('template_id')->nullable()->constrained('barcode_label_templates')->nullOnDelete();
                $table->foreignId('printed_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('printed_at');
                $table->timestamps();

                $table->index(['serial_number', 'printed_at']);
                $table->index(['batch_id']);
            });
        }

        if (Schema::hasTable('barcode_label_templates') && DB::table('barcode_label_templates')->count() === 0) {
            $now = now();
            DB::table('barcode_label_templates')->insert([
                [
                    'name' => 'Label Kecil 50x25 mm',
                    'width_mm' => 50,
                    'height_mm' => 25,
                    'is_active' => true,
                    'is_default' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                [
                    'name' => 'Label Sedang 70x40 mm',
                    'width_mm' => 70,
                    'height_mm' => 40,
                    'is_active' => true,
                    'is_default' => false,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
            ]);
        }

        ModuleAccessCatalog::syncModules();
    }

    public function down(): void
    {
        Schema::dropIfExists('serial_barcode_print_logs');
        Schema::dropIfExists('serial_barcode_print_batches');
        Schema::dropIfExists('serial_barcode_temps');
        Schema::dropIfExists('barcode_label_templates');
    }
};
