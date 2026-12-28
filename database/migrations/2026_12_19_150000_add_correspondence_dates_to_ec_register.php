<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('ec_register_entries', fn (Blueprint $table) => $table->date('received_on')->nullable());
        Schema::table('ec_register_revisions', fn (Blueprint $table) => $table->date('issue_date')->nullable());
    }

    public function down(): void
    {
        Schema::table('ec_register_revisions', fn (Blueprint $table) => $table->dropColumn('issue_date'));
        Schema::table('ec_register_entries', fn (Blueprint $table) => $table->dropColumn('received_on'));
    }
};
