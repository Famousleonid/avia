<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('notification_event_rules', function (Blueprint $table) {
            $table->string('email_subject_template')->nullable();
            $table->text('email_body_template')->nullable();
        });

        Schema::create('notification_event_emails', function (Blueprint $table) {
            $table->id();
            $table->foreignId('notification_event_rule_id')->constrained()->cascadeOnDelete();
            $table->string('event_key');
            $table->morphs('subject');
            $table->string('recipient_address', 254);
            $table->string('message_subject');
            $table->text('message_body');
            $table->char('repeat_key', 64)->nullable()->unique();
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('available_at');
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            $table->index(['sent_at', 'available_at']);
            $table->index(['event_key', 'subject_type', 'subject_id'], 'notification_event_email_subject');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notification_event_emails');
        Schema::table('notification_event_rules', function (Blueprint $table) {
            $table->dropColumn(['email_subject_template', 'email_body_template']);
        });
    }
};
