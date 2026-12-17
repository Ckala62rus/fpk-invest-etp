<?php

use App\Enums\EntityType;
use App\Models\User;
use App\Models\UserProfile;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_profiles', function (Blueprint $table) {
            $table->string('phone', 20)->nullable()->change();
            $table->string('director_name')->nullable()->change();
            $table->text('contact_persons')->nullable()->change();
            $table->timestamp('pd_consent_at')->nullable()->change();
        });

        DB::transaction(function (): void {
            User::query()
                ->where('account_type', 'employee')
                ->whereDoesntHave('profile')
                ->eachById(function (User $employee): void {
                    UserProfile::query()->updateOrCreate(
                        ['user_id' => $employee->id],
                        [
                            'entity_type' => EntityType::Individual,
                            'name' => $employee->login ?: "Сотрудник {$employee->id}",
                        ],
                    );
                });
        });
    }

    public function down(): void
    {
        Schema::table('user_profiles', function (Blueprint $table) {
            $table->string('phone', 20)->nullable(false)->change();
            $table->string('director_name')->nullable(false)->change();
            $table->text('contact_persons')->nullable(false)->change();
            $table->timestamp('pd_consent_at')->nullable(false)->change();
        });
    }
};
