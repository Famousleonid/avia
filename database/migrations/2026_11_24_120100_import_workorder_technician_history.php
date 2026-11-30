<?php

use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        app(\App\Services\Workorders\TechnicianHistory::class)->importActivityHistory();
    }

    public function down(): void
    {
        // Historical evidence must survive a code rollback.
    }
};
