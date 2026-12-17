<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement(
            "CREATE UNIQUE INDEX proposals_unique_active_per_participant_procedure
            ON proposals (procedure_id, user_id)
            WHERE status <> 'rejected'"
        );
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS proposals_unique_active_per_participant_procedure');
    }
};
