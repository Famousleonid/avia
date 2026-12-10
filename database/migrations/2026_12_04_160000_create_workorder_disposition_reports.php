<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('workorder_disposition_reports', function (Blueprint $table): void {
            $table->foreignId('workorder_id')->primary()->constrained()->cascadeOnDelete();
            $table->unsignedInteger('revision');
            $table->json('draft');
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('workorder_disposition_pdfs', function (Blueprint $table): void {
            $table->foreignId('workorder_id')->constrained('workorder_disposition_reports', 'workorder_id')->cascadeOnDelete();
            $table->unsignedInteger('revision');
            $table->string('path');
            $table->unsignedBigInteger('size');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at');
            $table->primary(['workorder_id', 'revision']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('workorder_disposition_pdfs');
        Schema::dropIfExists('workorder_disposition_reports');
    }
};
