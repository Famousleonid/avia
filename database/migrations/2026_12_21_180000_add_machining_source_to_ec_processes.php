<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tdr_processes', function (Blueprint $table): void {
            $table->foreignId('ec_source_machining_id')->nullable()->constrained('tdr_processes')->nullOnDelete();
            $table->unsignedBigInteger('ec_source_specification_id')->nullable();
            $table->unique(['ec_source_machining_id', 'ec_source_specification_id'], 'tdr_ec_machining_repair_unique');
        });
    }

    public function down(): void
    {
        Schema::table('tdr_processes', function (Blueprint $table): void {
            $table->dropForeign(['ec_source_machining_id']);
            $table->dropUnique('tdr_ec_machining_repair_unique');
            $table->dropColumn(['ec_source_machining_id', 'ec_source_specification_id']);
        });
    }
};
