<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workorders', fn (Blueprint $table) => $table->string('std_workflow_version', 24)->nullable());

        DB::table('workorders')->where('is_draft', false)->whereNull('std_workflow_version')
            ->update(['std_workflow_version' => 'legacy']);
    }

    public function down(): void
    {
        Schema::table('workorders', fn (Blueprint $table) => $table->dropColumn('std_workflow_version'));
    }
};
