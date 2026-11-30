<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('workorder_technician_transfers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workorder_id')->constrained()->cascadeOnDelete();
            // Keep IDs and name snapshots even if a user is removed later.
            $table->unsignedBigInteger('from_user_id')->nullable();
            $table->unsignedBigInteger('to_user_id')->nullable();
            $table->string('from_name')->nullable();
            $table->string('to_name')->nullable();
            $table->unsignedBigInteger('changed_by_id')->nullable();
            $table->string('changed_by_name')->nullable();
            $table->dateTime('transferred_at');
            $table->string('stage_name')->nullable();
            $table->text('note')->nullable();
            $table->unsignedBigInteger('source_activity_id')->nullable()->unique();
            $table->index(['workorder_id', 'transferred_at']);
            $table->index(['from_user_id', 'workorder_id']);
            $table->index(['to_user_id', 'workorder_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('workorder_technician_transfers');
    }
};
