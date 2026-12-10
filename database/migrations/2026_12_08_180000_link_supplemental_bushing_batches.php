<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wo_bushing_batches', function (Blueprint $table) {
            $table->foreignId('supplements_batch_id')->nullable()->constrained('wo_bushing_batches')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('wo_bushing_batches', function (Blueprint $table) {
            $table->dropConstrainedForeignId('supplements_batch_id');
        });
    }
};
