<?php

namespace App\Services;

use App\Models\EcRegisterEntry;
use App\Models\EcRepairLink;
use App\Models\Process;
use App\Models\ProcessName;
use App\Models\Tdr;
use App\Models\TdrProcess;
use App\Models\User;
use Illuminate\Validation\ValidationException;

final class MachiningEcRequests
{
    public function __construct(private readonly EcStandaloneRegister $register)
    {
    }

    public static function available(TdrProcess $machining, Tdr $tdr): bool
    {
        return $tdr->usesStandaloneEc() && ($machining->processName?->hasIdentity('Machining') ?? false);
    }

    public function editorState(TdrProcess $machining): array
    {
        $state = [];
        foreach ($machining->machiningEcRequests()->with(['ecRegisterEntry', 'ecRepairLinks'])->get() as $ec) {
            $locked = !$ec->ecRegisterEntry || !$this->register->canCancelDraft($ec->ecRegisterEntry);
            foreach ($ec->ecRepairIds() as $id) {
                $state[$id] = ['locked' => $locked];
            }
        }

        return $state;
    }

    /** Called under the Form #120 line lock and the part lock from Edit Machining. */
    public function sync(TdrProcess $machining, Tdr $tdr, array $requested, ?User $actor, ?string $confirmation = null): void
    {
        $repairs = TdrProcess::normalizeStoredProcessIds($machining->processes);
        if (!self::available($machining, $tdr) || array_diff($requested, $repairs)) {
            throw ValidationException::withMessages(['ec_request_specs' => 'Select a repair in this Machining row before requesting EC.']);
        }

        $existing = $machining->machiningEcRequests()->with('ecRepairLinks')->lockForUpdate()->get();
        $assigned = $existing->flatMap(fn ($ec) => $ec->ecRepairIds())->all();
        // Use the machining order, regardless of the order in which the boxes were checked.
        $added = array_values(array_diff(array_intersect($repairs, $requested), $assigned));
        $target = null;
        if ($added) {
            if (!$tdr->workorder || $tdr->workorder->is_draft) {
                throw ValidationException::withMessages(['ec_request_specs' => 'Register the Work Order before requesting EC.']);
            }
            $target = $this->openPackage($machining, $tdr, true);
            if ($target && !$this->register->canCancelDraft($target->ecRegisterEntry)) {
                $card = $target->ecRegisterEntry;
                if (!$this->canConfirm($actor) || $confirmation !== $card->id.':'.$card->version) {
                    $this->blocked();
                }
            } elseif ($confirmation !== null) {
                throw ValidationException::withMessages(['ec_request_specs' => 'The draft changed. Reopen Machining to review it.']);
            }
        }

        foreach ($existing as $ec) {
            if ($target?->is($ec)) {
                continue;
            }
            $ids = $ec->ecRepairIds();
            $keep = array_values(array_intersect($ids, $requested));
            if ($ids === $keep) {
                continue;
            }
            if (!$keep && $ec->ec_source_specification_id) {
                $this->register->archiveDraftFromTdr($ec, $actor, true);
                abort_unless($ec->delete(), 422, 'The EC request could not be removed.');
            } else {
                $this->updatePackage($ec, $machining, $keep);
            }
        }
        if (!$added) {
            return;
        }

        if ($target) {
            $keep = array_intersect($target->ecRepairIds(), $requested);
            $this->updatePackage($target, $machining, array_merge($keep, $added));
            return;
        }

        $links = $this->newLinks($machining, $added, 0);
        $ec = $this->register->insertProcess($tdr, [
            'process_names_id' => ProcessName::whereIdentityName('EC')->firstOrFail()->id,
            'ec_source_machining_id' => $machining->id,
        ] + $this->generatedFields($links), $machining);
        $ec->ecRepairLinks()->createMany($links);
        $this->register->createDraft($ec, $tdr, $actor);
    }

    private function updatePackage(TdrProcess $ec, TdrProcess $machining, array $ids): void
    {
        $card = $ec->ecRegisterEntry()->managedByStandaloneEc()->lockForUpdate()->first();
        if (!$card || (array_diff($ec->ecRepairIds(), $ids) && !$this->register->canCancelDraft($card))) {
            $this->blocked();
        }
        $previous = $ec->ecRepairLinks;
        $new = $this->newLinks($machining, array_diff($ids, $ec->ecRepairIds()), (int) $previous->max('position'));
        $ec->ecRepairLinks()->whereNotIn('specification_id', $ids)->delete();
        $ec->ecRepairLinks()->createMany($new);
        $ec->unsetRelation('ecRepairLinks');

        // A pre-existing standalone EC owns its original text and specifications.
        // Only generated packages use the first repair as the compatibility reference.
        if ($ec->ec_source_specification_id) {
            $ec->fill($this->generatedFields($ec->ecRepairLinks->toArray()));
        }
        $ec->ec_source_machining_id = $ids ? $machining->id : null;
        $ec->save();
        $card->increment('version');
    }

    private function newLinks(TdrProcess $machining, array $ids, int $position): array
    {
        $names = Process::whereKey($ids)->pluck('process', 'id');
        $links = [];
        foreach ($ids as $id) {
            if (!$names->has($id)) {
                throw ValidationException::withMessages(['ec_request_specs' => 'The repair is no longer available. Reload Machining.']);
            }
            $links[] = [
                'specification_id' => $id, 'position' => ++$position, 'repair_name' => $names[$id],
                'repair_description' => trim($machining->descriptionForSpecification($id)),
            ];
        }

        return $links;
    }

    private function generatedFields(array $links): array
    {
        $first = $links[0];
        $description = count($links) === 1 && $first['position'] === 1
            ? 'Machining repair: '.$first['repair_name'].(filled($first['repair_description']) ? "\n".$first['repair_description'] : '')
            : implode("\n", array_map(fn ($link) => (new EcRepairLink($link))->line(true), $links));

        return ['ec_source_specification_id' => $first['specification_id'],
            'processes' => array_column($links, 'specification_id'), 'description' => $description];
    }

    /** Pre-migration machining requests are read through their original single link, never coalesced. */
    private function openPackage(TdrProcess $machining, Tdr $tdr, bool $lock): ?TdrProcess
    {
        $rows = $tdr->tdrProcesses()->orderBy('id')->with(['processName', 'ecRepairLinks'])
            ->when($lock, fn ($q) => $q->lockForUpdate())->get();
        $candidates = [];
        $adjacent = false;
        foreach ($rows as $row) {
            if ($row->is($machining)) {
                $adjacent = true;
                continue;
            }
            if (!EcStandaloneRegister::isStandaloneProcess($row)) {
                $adjacent = false;
                continue;
            }
            $linked = $row->ec_source_machining_id === $machining->id && $row->ecRepairLinks->isNotEmpty();
            if (!$linked && (!$adjacent || $row->ec_source_machining_id || $row->in_traveler || $machining->in_traveler)) {
                continue;
            }
            $card = $row->ecRegisterEntry()->managedByStandaloneEc()->where('workorder_id', $tdr->workorder_id)
                ->where('type', 'CONC')->where('status', 'draft')->when($lock, fn ($q) => $q->lockForUpdate())->first();
            if (!$card || $row->date_start || $row->date_finish || $row->hasAssignedExternalRo()
                || $this->register->hasCorrespondence($card)) {
                continue;
            }
            $row->setRelation('ecRegisterEntry', $card);
            $candidates[] = $row;
        }
        if (count($candidates) > 1) {
            if ($lock) {
                throw ValidationException::withMessages(['ec_request_specs' => 'Multiple EC drafts. Contact a manager or administrator.']);
            }
            return null;
        }

        return $candidates[0] ?? null;
    }

    private function canConfirm(?User $actor): bool
    {
        return $actor && $actor->can('ec.access') && ($actor->isSystemAdmin() || $actor->roleIs(['Admin', 'Manager']));
    }

    public function confirmationCard(TdrProcess $machining, Tdr $tdr, ?User $actor): ?EcRegisterEntry
    {
        if (!$this->canConfirm($actor)) {
            return null;
        }
        $card = $this->openPackage($machining, $tdr, false)?->ecRegisterEntry;

        return $card && !$this->register->canCancelDraft($card) ? $card : null;
    }

    private function blocked(): never
    {
        throw ValidationException::withMessages(['rows' => 'To change this EC request, contact a manager or administrator.']);
    }

    public static function guardRepairs(TdrProcess $machining, array $remaining): void
    {
        foreach ($machining->machiningEcRequests()->with('ecRepairLinks')->get() as $ec) {
            if (array_diff($ec->ecRepairIds(), $remaining)) {
                throw ValidationException::withMessages(['processes' => 'Resolve the EC request for this repair before removing it from Machining.']);
            }
        }
    }
}
