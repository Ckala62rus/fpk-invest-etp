<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Добавляет снимок вложений, прикладываемых к внешним приглашениям.
     */
    public function up(): void
    {
        Schema::table('external_invite_batches', function (Blueprint $table): void {
            $table->jsonb('attachments')
                ->nullable()
                ->after('duplicates_skipped')
                ->comment('Снимок файлов, приложенных к письму');
        });
    }

    /**
     * @return void
     */
    public function down(): void
    {
        Schema::table('external_invite_batches', function (Blueprint $table): void {
            $table->dropColumn('attachments');
        });
    }
};
