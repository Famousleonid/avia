<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('ec_register_entries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workorder_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('tdr_process_id')->nullable()->unique()->constrained()->nullOnDelete();
            $table->string('workorder_number', 100)->nullable()->index();
            $table->unsignedInteger('form_line')->nullable();
            $table->string('type', 12)->default('CONC');
            $table->string('description', 500);
            $table->string('assembly_part_number', 150)->nullable();
            $table->string('affected_part_number', 150)->nullable();
            $table->string('applicability', 150)->nullable();
            $table->string('applicability_variant', 150)->nullable();
            $table->string('approval_number', 100)->nullable();
            $table->date('issue_date')->nullable()->index();
            $table->date('sent_on')->nullable();
            $table->string('status', 12)->default('draft')->index();
            $table->text('notes')->nullable();
            $table->string('sample_key')->nullable()->unique();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();
        });

        Schema::create('ec_register_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('entry_id')->constrained('ec_register_entries');
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('actor');
            $table->string('action', 32);
            $table->json('details');
            $table->timestamp('created_at');
        });

        DB::table('document_categories')->where('key', 'ec_approved')->update(['name' => 'EC', 'deleted_at' => null]);
    }

    public function down(): void
    {
        DB::table('document_categories')->where('key', 'ec_approved')->where('name', 'EC')
            ->update(['name' => 'EC Approved (OEM)']);
        Schema::dropIfExists('ec_register_events');
        Schema::dropIfExists('ec_register_entries');
    }
};
