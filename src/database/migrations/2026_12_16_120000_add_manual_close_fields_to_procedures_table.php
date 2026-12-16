<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('procedures', function (Blueprint $table): void {
            $table->timestamp('manual_closed_at')->nullable()->after('completed_at');
            $table->foreignId('manual_closed_by')->nullable()->after('manual_closed_at')
                ->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('procedures', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('manual_closed_by');
            $table->dropColumn('manual_closed_at');
        });
    }
};
