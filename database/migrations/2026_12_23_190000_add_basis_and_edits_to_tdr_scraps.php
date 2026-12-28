<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tdr_scraps', function (Blueprint $table) {
            $table->string('basis', 20)->nullable();
            $table->text('basis_label')->nullable();
            $table->text('description')->nullable();
            $table->json('edit_history')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('tdr_scraps', function (Blueprint $table) {
            $table->dropColumn(['basis', 'basis_label', 'description', 'edit_history']);
        });
    }
};
