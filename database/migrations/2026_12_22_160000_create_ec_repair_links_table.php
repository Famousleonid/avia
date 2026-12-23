<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Existing single-repair requests keep their original TDR references.
        Schema::create('ec_repair_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ec_process_id')->constrained('tdr_processes')->cascadeOnDelete();
            $table->unsignedBigInteger('specification_id');
            $table->unsignedInteger('position');
            $table->text('repair_name');
            $table->text('repair_description')->nullable();
            $table->unique(['ec_process_id', 'specification_id']);
            $table->unique(['ec_process_id', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ec_repair_links');
    }
};
