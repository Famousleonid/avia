<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('rm_reports', 'archived_at')) {
            Schema::table('rm_reports', fn (Blueprint $table) => $table->timestamp('archived_at')->nullable());
        }
    }

    public function down(): void
    {
        Schema::table('rm_reports', fn (Blueprint $table) => $table->dropColumn('archived_at'));
    }
};
