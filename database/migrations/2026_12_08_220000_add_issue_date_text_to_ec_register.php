<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('ec_register_entries', function (Blueprint $table): void {
            $table->string('issue_date_text', 255)->nullable()->after('issue_date');
        });
    }

    public function down(): void
    {
        Schema::table('ec_register_entries', function (Blueprint $table): void {
            $table->dropColumn('issue_date_text');
        });
    }
};
