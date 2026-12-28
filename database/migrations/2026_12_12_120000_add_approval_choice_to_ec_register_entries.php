<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ec_register_entries', fn (Blueprint $table) => $table->json('approval_choice')->nullable()->after('approval_number'));
    }

    public function down(): void
    {
        Schema::table('ec_register_entries', fn (Blueprint $table) => $table->dropColumn('approval_choice'));
    }
};
