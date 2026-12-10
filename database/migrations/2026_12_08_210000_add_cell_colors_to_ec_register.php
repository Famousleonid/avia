<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('ec_register_entries', function (Blueprint $table): void {
            $table->json('cell_colors')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('ec_register_entries', function (Blueprint $table): void {
            $table->dropColumn('cell_colors');
        });
    }
};
