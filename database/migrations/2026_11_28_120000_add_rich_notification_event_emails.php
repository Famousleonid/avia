<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('notification_event_rules', function (Blueprint $table) {
            $table->json('email_body_rich_template')->nullable();
        });
        Schema::table('notification_event_emails', function (Blueprint $table) {
            $table->mediumText('message_html')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('notification_event_emails', function (Blueprint $table) {
            $table->dropColumn('message_html');
        });
        Schema::table('notification_event_rules', function (Blueprint $table) {
            $table->dropColumn('email_body_rich_template');
        });
    }
};
