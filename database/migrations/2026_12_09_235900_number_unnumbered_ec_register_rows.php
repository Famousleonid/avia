<?php

use App\Models\EcRegisterEntry;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        EcRegisterEntry::withFormLineLock(function (): void {
            $sections = EcRegisterEntry::query()->visible()->whereNull('form_line')->inEntryOrder()->get()->groupBy('type');

            foreach ($sections as $type => $entries) {
                $line = EcRegisterEntry::nextFormLine($type);
                foreach ($entries as $entry) {
                    $entry->form_line = $line++;
                    $entry->version++;
                    $entry->save();
                    $entry->events()->create([
                        'actor' => 'System',
                        'action' => 'Updated',
                        'details' => ['before' => ['form_line' => null], 'after' => ['form_line' => $entry->form_line]],
                    ]);
                }
            }
        });
    }

    public function down(): void
    {
        // Assigned numbers are part of the register history.
    }
};
