<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tdr_scraps', function (Blueprint $table) {
            $table->string('replacement_origin', 16)->nullable();
            $table->boolean('previous_use_process_forms')->nullable();
            $table->timestamp('undone_at')->nullable();
            $table->foreignId('undone_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('undo_reason', 1000)->nullable();
            $table->string('undo_order_action', 16)->nullable();
            $table->json('undo_snapshot')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('tdr_scraps', function (Blueprint $table) {
            $table->dropConstrainedForeignId('undone_by');
            $table->dropColumn(['replacement_origin', 'previous_use_process_forms', 'undone_at',
                'undo_reason', 'undo_order_action', 'undo_snapshot']);
        });
    }
};
