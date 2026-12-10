<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workorders', function (Blueprint $table): void {
            $table->date('wo_estimate_sent_at')->nullable();
        });

        Schema::create('marketing_wo_estimate_open_reminders', function (Blueprint $table): void {
            $table->foreignId('workorder_id')->primary()->constrained('workorders')->cascadeOnDelete();
            $table->json('recipients')->nullable();
            $table->dateTime('sent_at')->nullable();
            $table->text('mail_error')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('marketing_wo_estimate_open_reminders');
        Schema::table('workorders', function (Blueprint $table): void {
            $table->dropColumn('wo_estimate_sent_at');
        });
    }
};
