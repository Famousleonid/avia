<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('workorder_std_adjustments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workorder_id')->constrained()->cascadeOnDelete();
            $table->foreignId('manual_id')->constrained()->cascadeOnDelete();
            $table->foreignId('component_id')->constrained()->cascadeOnDelete();
            $table->string('std_type', 16);
            $table->unsignedInteger('added_qty')->nullable();
            $table->string('process', 1000)->nullable();
            $table->boolean('crossed_out')->default(false);
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
            $table->unique(['workorder_id', 'std_type', 'manual_id', 'component_id'], 'wo_std_adjustment_position');
        });

        Schema::table('workorder_kit_prl_crossouts', function (Blueprint $table): void {
            $table->string('form_type', 8)->default('kit');
            $table->unique(['workorder_id', 'component_id', 'form_type'], 'wo_prl_crossouts_form_position');
        });
        Schema::table('workorder_kit_prl_crossouts', function (Blueprint $table): void {
            $table->dropUnique('wo_kit_prl_crossouts_wo_component_unique');
        });

        Schema::table('workorder_part_receipts', function (Blueprint $table): void {
            $table->unsignedInteger('paint_required_qty')->default(0);
            $table->foreignId('paint_component_id')->nullable()->constrained('components')->nullOnDelete();
            $table->string('paint_process', 1000)->nullable();
        });

        Schema::table('tdrs', function (Blueprint $table): void {
            $table->foreignId('manual_service_bulletin_id')->nullable()->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('tdrs', fn (Blueprint $table) => $table->dropConstrainedForeignId('manual_service_bulletin_id'));
        Schema::table('workorder_part_receipts', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('paint_component_id');
            $table->dropColumn(['paint_required_qty', 'paint_process']);
        });

        DB::table('workorder_kit_prl_crossouts')->where('form_type', 'rpr')->delete();
        Schema::table('workorder_kit_prl_crossouts', function (Blueprint $table): void {
            $table->unique(['workorder_id', 'component_id'], 'wo_kit_prl_crossouts_wo_component_unique');
        });
        Schema::table('workorder_kit_prl_crossouts', function (Blueprint $table): void {
            $table->dropUnique('wo_prl_crossouts_form_position');
            $table->dropColumn('form_type');
        });
        Schema::dropIfExists('workorder_std_adjustments');
    }
};
