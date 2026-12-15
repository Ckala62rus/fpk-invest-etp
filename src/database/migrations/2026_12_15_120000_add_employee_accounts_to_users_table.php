<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('login', 64)->nullable()->unique()->after('inn')->comment('Логин внутреннего сотрудника');
            $table->string('account_type', 24)->default('counterparty')->after('login')->index()->comment('Тип учётной записи: counterparty или employee');
            $table->string('inn', 12)->nullable()->change();
        });

        DB::statement("UPDATE users SET account_type = 'employee' WHERE id IN (SELECT model_id FROM model_has_roles WHERE model_type = 'App\\Models\\User' AND role_id IN (SELECT id FROM roles WHERE name IN ('super_admin', 'trade_admin', 'auditor')))");
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['account_type']);
            $table->dropUnique(['login']);
            $table->dropColumn(['login', 'account_type']);
            $table->string('inn', 12)->nullable(false)->change();
        });
    }
};
