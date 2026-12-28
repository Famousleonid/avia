<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tdr_scraps', function (Blueprint $table) {
            $table->foreignId('ec_register_entry_id')->nullable()->constrained('ec_register_entries')->restrictOnDelete();
            $table->foreignId('ec_register_revision_id')->nullable()->constrained('ec_register_revisions')->restrictOnDelete();
            $table->string('decision_source', 20)->default('tdr');
        });
    }

    public function down(): void
    {
        Schema::table('tdr_scraps', function (Blueprint $table) {
            $table->dropConstrainedForeignId('ec_register_revision_id');
            $table->dropConstrainedForeignId('ec_register_entry_id');
            $table->dropColumn('decision_source');
        });
    }
};
