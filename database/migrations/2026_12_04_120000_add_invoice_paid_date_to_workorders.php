<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workorders', function (Blueprint $table): void {
            $table->date('sales_invoice_paid_at')->nullable();
            $table->string('invoice_paid_changed_by')->nullable();
            $table->timestamp('invoice_paid_changed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('workorders', function (Blueprint $table): void {
            $table->dropColumn(['sales_invoice_paid_at', 'invoice_paid_changed_by', 'invoice_paid_changed_at']);
        });
    }
};
