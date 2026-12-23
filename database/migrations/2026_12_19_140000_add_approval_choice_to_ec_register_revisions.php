<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('ec_register_revisions', function (Blueprint $table): void {
            $table->json('approval_choice')->nullable()->after('approval_number');
        });
    }

    public function down(): void
    {
        Schema::table('ec_register_revisions', function (Blueprint $table): void {
            $table->dropColumn('approval_choice');
        });
    }
};
