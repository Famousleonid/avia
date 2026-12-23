<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLES = ['ec_register_entries', 'ec_register_revisions'];

    public function up(): void
    {
        foreach (self::TABLES as $name) {
            if (!Schema::hasColumn($name, 'ec_fee')) {
                Schema::table($name, fn (Blueprint $table) => $table->decimal('ec_fee', 12, 2)->nullable());
            }
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropColumn('ec_fee'));
        }
    }
};
