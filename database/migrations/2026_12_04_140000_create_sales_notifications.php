<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sales_notifications', function (Blueprint $table): void {
            $table->id();
            $table->string('category', 24);
            $table->string('source_key', 100)->nullable()->unique();
            $table->foreignId('workorder_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('title', 120);
            $table->string('context', 255);
            $table->text('message');
            $table->timestamp('created_at');
            $table->index(['category', 'id']);
            $table->index(['workorder_id', 'category']);
        });

        Schema::create('sales_notification_states', function (Blueprint $table): void {
            $table->foreignId('sales_notification_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamp('read_at')->nullable();
            $table->timestamp('cleared_at')->nullable();
            $table->primary(['sales_notification_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sales_notification_states');
        Schema::dropIfExists('sales_notifications');
    }
};
