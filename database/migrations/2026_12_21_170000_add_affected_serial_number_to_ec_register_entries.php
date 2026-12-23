<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('ec_register_entries', 'affected_serial_number')) {
            Schema::table('ec_register_entries', fn (Blueprint $table) => $table->string('affected_serial_number')->nullable());
        }

        DB::table('ec_register_entries as entry')
            ->join('tdr_processes as process', 'process.id', '=', 'entry.tdr_process_id')
            ->join('tdrs as tdr', 'tdr.id', '=', 'process.tdrs_id')
            ->whereColumn('entry.workorder_id', 'tdr.workorder_id')
            ->whereNull('entry.affected_serial_number')
            ->whereRaw("UPPER(TRIM(tdr.serial_number)) NOT IN ('', 'NSN', 'N/S/N', 'N/A', 'UNKNOWN', '-', '—')")
            ->update(['entry.affected_serial_number' => DB::raw('TRIM(tdr.serial_number)')]);
    }

    public function down(): void
    {
        Schema::table('ec_register_entries', fn (Blueprint $table) => $table->dropColumn('affected_serial_number'));
    }
};
