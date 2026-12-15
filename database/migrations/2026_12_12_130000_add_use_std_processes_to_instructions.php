<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('instructions', function (Blueprint $table): void {
            $table->boolean('use_std_processes')->default(false);
        });

        DB::table('instructions')
            ->whereRaw('LOWER(TRIM(name)) = ?', ['overhaul'])
            ->update(['use_std_processes' => true]);
    }

    public function down(): void
    {
        Schema::table('instructions', function (Blueprint $table): void {
            $table->dropColumn('use_std_processes');
        });
    }
};
