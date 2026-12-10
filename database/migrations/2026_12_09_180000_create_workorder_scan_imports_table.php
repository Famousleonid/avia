<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('workorder_scan_imports', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->char('fingerprint', 64);
            $table->foreignId('media_id')->nullable()->unique()->constrained('media')->nullOnDelete();
            $table->foreignId('workorder_id')->nullable()->constrained()->nullOnDelete();
            $table->string('workorder_number', 32)->nullable();
            $table->string('process_name', 160)->nullable();
            $table->string('original_name')->nullable();
            $table->timestamp('completed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('workorder_scan_imports');
    }
};
