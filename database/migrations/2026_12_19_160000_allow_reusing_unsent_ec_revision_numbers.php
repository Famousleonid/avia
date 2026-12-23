<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('ec_register_revisions', function (Blueprint $table): void {
            $table->boolean('number_released')->default(false);
            $table->unsignedInteger('reserved_number')->nullable()
                ->storedAs('case when deleted_at is not null and number_released then null else number end');
        });
        Schema::table('ec_register_revisions', function (Blueprint $table): void {
            $table->unique(['entry_id', 'reserved_number'], 'ec_revisions_reserved_number_unique');
        });

        // An older deletion qualifies only when the audit identifies the draft and no later number was assigned.
        $revisionEvent = static fn ($query) => $query->selectRaw('1')->from('ec_register_events as events')
            ->whereColumn('events.entry_id', 'revision.entry_id')
            ->whereColumn('events.details->revision_id', 'revision.id');
        $releasable = DB::table('ec_register_revisions as revision')
            ->whereNotNull('revision.deleted_at')
            ->whereNull('revision.sent_on')
            ->whereNull('revision.received_on')
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('ec_register_revisions as later')
                ->whereColumn('later.entry_id', 'revision.entry_id')->whereColumn('later.number', '>', 'revision.number'))
            ->whereExists(fn ($query) => $revisionEvent($query)->where('events.action', 'Revision created'))
            ->whereExists(fn ($query) => $revisionEvent($query)->where('events.action', 'Revision deleted'))
            ->whereNotExists(fn ($query) => $revisionEvent($query)->whereIn('events.action', ['Revision created', 'Revision updated'])
                ->where(fn ($dates) => $dates->whereNotNull('events.details->fields->sent_on')
                    ->orWhereNotNull('events.details->fields->received_on')))
            ->pluck('revision.id');
        DB::table('ec_register_revisions')->whereIn('id', $releasable)->update(['number_released' => true]);

        Schema::table('ec_register_revisions', function (Blueprint $table): void {
            $table->dropUnique(['entry_id', 'number']);
        });
    }

    public function down(): void
    {
        if (DB::table('ec_register_revisions')->select('entry_id', 'number')->groupBy('entry_id', 'number')
            ->havingRaw('COUNT(*) > 1')->exists()) {
            throw new RuntimeException('The old revision index cannot be restored after numbers have been reused.');
        }

        Schema::table('ec_register_revisions', function (Blueprint $table): void {
            $table->unique(['entry_id', 'number']);
        });
        Schema::table('ec_register_revisions', function (Blueprint $table): void {
            $table->dropUnique('ec_revisions_reserved_number_unique');
            $table->dropColumn(['reserved_number', 'number_released']);
        });
    }
};
