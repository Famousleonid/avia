<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // The normal reader rebuilds these derived rows with Complete Unit scope.
        DB::table('workorders')
            ->whereNull('scope_type')
            ->whereNull('modified_scope_part_group_option_id')
            ->select('id')
            ->chunkById(500, function ($workorders): void {
                DB::table('workorder_std_process_items')
                    ->whereIn('workorder_id', $workorders->pluck('id'))
                    ->delete();
            });
    }

    public function down(): void
    {
        // STD items are derived from the current workorder and manual.
    }
};
