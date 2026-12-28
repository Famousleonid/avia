<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tdr_scraps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tdr_id')->constrained('tdrs')->restrictOnDelete();
            $table->foreignId('process_id')->nullable()->constrained('tdr_processes')->restrictOnDelete();
            $table->foreignId('replacement_id')->nullable()->constrained('tdrs')->restrictOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->date('scrapped_on');
            $table->text('reason');
            $table->json('process_states');
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tdr_scraps');
    }
};
