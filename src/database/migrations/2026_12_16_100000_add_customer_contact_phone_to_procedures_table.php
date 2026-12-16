<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Добавляет служебный телефон контактного лица заказчика для запросов КП.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::table('procedures', function (Blueprint $table): void {
            $table->string('customer_contact_phone', 30)
                ->nullable()
                ->after('customer_contact_name')
                ->comment('Телефон заказчика (скрыто от участников)');
        });
    }

    /**
     * @return void
     */
    public function down(): void
    {
        Schema::table('procedures', function (Blueprint $table): void {
            $table->dropColumn('customer_contact_phone');
        });
    }
};
