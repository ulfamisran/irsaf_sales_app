<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('authorization_requests')) {
            return;
        }

        Schema::table('authorization_requests', function (Blueprint $table) {
            if (! Schema::hasColumn('authorization_requests', 'revoked_by')) {
                $table->foreignId('revoked_by')->nullable()->after('notes')->constrained('users')->nullOnDelete();
            }
            if (! Schema::hasColumn('authorization_requests', 'revoked_at')) {
                $table->timestamp('revoked_at')->nullable()->after('revoked_by');
            }
            if (! Schema::hasColumn('authorization_requests', 'revoke_reason')) {
                $table->string('revoke_reason', 500)->nullable()->after('revoked_at');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('authorization_requests')) {
            return;
        }

        Schema::table('authorization_requests', function (Blueprint $table) {
            if (Schema::hasColumn('authorization_requests', 'revoked_by')) {
                $table->dropConstrainedForeignId('revoked_by');
            }
            if (Schema::hasColumn('authorization_requests', 'revoke_reason')) {
                $table->dropColumn('revoke_reason');
            }
            if (Schema::hasColumn('authorization_requests', 'revoked_at')) {
                $table->dropColumn('revoked_at');
            }
        });
    }
};
