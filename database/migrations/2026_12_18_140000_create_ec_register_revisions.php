<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('ec_register_revisions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('entry_id')->constrained('ec_register_entries');
            $table->unsignedInteger('number');
            $table->uuid('creation_token')->nullable();
            $table->string('approval_number', 100)->nullable();
            $table->date('sent_on')->nullable();
            $table->date('received_on')->nullable();
            $table->text('notes')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();
            $table->unique(['entry_id', 'number']);
            $table->unique(['entry_id', 'creation_token']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ec_register_revisions');
    }
};
