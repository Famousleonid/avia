<?php

namespace App\Services;

use App\Models\EcRegisterEntry;
use App\Models\ProcessName;
use App\Models\Tdr;
use App\Models\TdrProcess;
use App\Models\User;
use App\Models\Workorder;

final class EcMachiningRegister
{
    public function reconcile(int $workorderId, bool $allowCreation, ?User $actor): void
    {
        // This is called after the process transaction commits. Serialize against
        // other reconciliations and manual allocation of Form #120 row numbers.
        EcRegisterEntry::withFormLineLock(function () use ($workorderId, $allowCreation, $actor): void {
            $workorder = Workorder::find($workorderId);
            if (!$workorder || $workorder->is_draft) {
                return;
            }

            $tdrs = $workorder->tdrs()->where('standalone_ec_workflow', false)->whereHas('tdrProcesses.processName',
                fn ($query) => $query->whereIdentityName('Machining (EC)'))
                ->with(['component', 'orderComponent'])->orderBy('id')->limit(2)->get();

            $entries = EcRegisterEntry::query()->visible()->forActiveRoutes()->whereBelongsTo($workorder)->where('type', 'CONC');
            $managed = (clone $entries)->managedByMachining();

            if ($tdrs->isEmpty()) {
                foreach ($managed->lockForUpdate()->get() as $entry) {
                    if ($entry->revisions()->exists()) {
                        continue;
                    }
                    $entry->recordEvent('Deleted', ['source' => EcRegisterEntry::MACHINING_SOURCE, 'workorder_id' => $workorderId,
                        'form_line' => $entry->form_line], $actor, 'Machining (EC)');
                    $entry->version++;
                    $entry->save();
                    $entry->delete();
                }
                return;
            }

            if (!$allowCreation || $entries->whereDoesntHave('events', fn ($events) => $events
                ->where('action', 'Created')->where('details->source', EcRegisterEntry::STANDALONE_SOURCE))->exists()) {
                return;
            }

            $entry = $managed->onlyTrashed()->whereHas('latestDeletion',
                fn ($events) => $events->where('details->source', EcRegisterEntry::MACHINING_SOURCE))
                ->latest('deleted_at')->latest('id')->lockForUpdate()->first();

            if ($entry) {
                $numberTaken = EcRegisterEntry::query()->visible()->where('type', $entry->type)
                    ->where('form_line', $entry->form_line)->exists();
                if ($numberTaken) {
                    $entry->form_line = EcRegisterEntry::nextFormLine($entry->type);
                }
                $entry->version++;
                $entry->restore();
                $entry->recordEvent('Restored', ['source' => EcRegisterEntry::MACHINING_SOURCE, 'workorder_id' => $workorderId,
                    'form_line' => $entry->form_line], $actor, 'Machining (EC)');
                return;
            }

            $tdr = $tdrs->count() === 1 ? $tdrs->first() : null;
            $fields = EcWorkorderFields::forWorkorder($workorder, $tdr);
            $fields['description'] ??= '';
            $entry = EcRegisterEntry::query()->create($fields + [
                'workorder_id' => $workorderId, 'workorder_number' => 'W '.$workorder->number,
                'affected_serial_number' => EcRegisterEntry::knownSerial($tdr?->serial_number),
                'form_line' => EcRegisterEntry::nextFormLine('CONC'), 'type' => 'CONC',
                'status' => 'draft', 'version' => 1,
            ]);
            $entry->recordEvent('Created', $entry->getAttributes() + ['source' => EcRegisterEntry::MACHINING_SOURCE], $actor, 'Machining (EC)');
        });
    }

    public function processChange(TdrProcess $process, ?int $oldName, ?int $oldTdr, ?int $newName, ?int $newTdr): void
    {
        $names = array_filter([$oldName, $newName]);
        if (!$names) {
            return;
        }
        $machining = ProcessName::query()->whereKey($names)
            ->whereIdentityName('Machining (EC)')->pluck('id');
        $actor = auth()->user();
        $legacyTdrs = Tdr::query()->where('standalone_ec_workflow', false);
        $oldOrder = $machining->contains($oldName) ? (clone $legacyTdrs)->whereKey($oldTdr)->value('workorder_id') : null;
        $newOrder = $machining->contains($newName) ? (clone $legacyTdrs)->whereKey($newTdr)->value('workorder_id') : null;
        if ($oldOrder && $oldOrder !== $newOrder) {
            $this->afterCommit($process, $oldOrder, false, $actor);
        }
        if ($newOrder && $newOrder !== $oldOrder) {
            $this->afterCommit($process, $newOrder, true, $actor);
        }
    }

    public function afterCommit(Tdr|TdrProcess $model, int $workorderId, bool $allowCreation, ?User $actor): void
    {
        $sync = fn () => $this->reconcile($workorderId, $allowCreation, $actor);
        $connection = $model->getConnection();
        if ($connection->transactionLevel() > 0) {
            $connection->afterCommit($sync);
        } else {
            $sync();
        }
    }
}
