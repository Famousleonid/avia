<?php

namespace App\Services;

use App\Models\{EcRegisterEntry, ProcessName, Tdr, TdrProcess, User, Workorder};
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class TdrScrapDetails
{
    public const BASES = [
        'inspection' => 'Inspection',
        'cleaning' => 'Cleaning',
        'polishing' => 'Polishing',
    ];

    public static function rules(): array
    {
        return [
            'basis' => 'sometimes|required|in:'.implode(',', array_keys(self::BASES)).',other,process',
            'basis_detail' => 'nullable|required_if:basis,other|prohibited_unless:basis,other|string|max:120',
            'process_id' => 'nullable|required_if:basis,process|integer|min:1',
            'machining_status' => 'missing',
            'machining_start' => 'missing',
            'machining_finish' => 'missing',
            'performed' => 'sometimes|array',
            'performed.*' => 'required|array',
            'performed.*.*' => 'required|boolean',
            'traveler_performed' => 'sometimes|array',
            'traveler_performed.*' => 'required|array',
            'traveler_performed.*.*' => 'required|boolean',
            'scrap_reason' => 'required|string|max:1000',
            'description' => 'nullable|string|max:1000',
            'scrapped_on' => 'sometimes|required|date_format:Y-m-d|before_or_equal:today',
        ];
    }

    public static function viaEc(object $scrap): bool
    {
        return $scrap->ec_register_entry_id || $scrap->decision_source !== 'tdr';
    }

    public static function canManage(User $actor, Workorder $wo): bool
    {
        if ($actor->roleIs(['Admin', 'Manager'])) {
            return true;
        }
        if (!$wo->user_id) {
            return false;
        }
        if ($actor->roleIs('Technician')) {
            return $actor->id === (int) $wo->user_id;
        }

        return $actor->roleIs('Team Leader') && $actor->team_id !== null
            && User::whereKey($wo->user_id)->where('team_id', $actor->team_id)->has('team')->exists();
    }

    public static function canEdit(User $actor, object $scrap, Workorder $wo): bool
    {
        return self::canManage($actor, $wo) && (!self::viaEc($scrap) || $actor->can('ec.access'));
    }

    public static function eligible(TdrProcess $step): bool
    {
        return !$step->processName?->hasIdentity('EC')
            && (self::machiningSpecs($step) || TdrScrap::state($step) !== 'Cancelled');
    }

    public static function machiningSpecs(TdrProcess $step): array
    {
        $internal = !$step->in_traveler && !$step->hasAssignedExternalRo()
            && $step->processName?->allowsManualDateEditing()
            && in_array($step->processName->identityName(), ['Machining', 'Machining (AT)', ...ProcessName::LEGACY_INTERNAL_MACHINING_NAMES], true);

        return $internal ? TdrProcess::normalizeStoredProcessIds($step->processes) : [];
    }

    public static function travelerGroups(Collection $steps): Collection
    {
        return $steps->filter(fn (TdrProcess $step) => $step->in_traveler && !$step->processName?->hasIdentity('EC'))
            ->sortBy([['sort_order', 'asc'], ['id', 'asc']])
            ->groupBy(fn (TdrProcess $step) => (int) ($step->traveler_group ?: 1))
            ->filter(fn ($group) => $group->contains(fn ($step) => self::eligible($step)));
    }

    /** Store findings on the disposition, never on the live route. */
    public static function withPerformed(array $states, Collection $steps, array $data): array
    {
        $rows = $steps->keyBy('id');
        foreach ($data['performed'] ?? [] as $id => $values) {
            $step = $rows->get($id);
            $specs = $step ? self::machiningSpecs($step) : [];
            // The form posts every checkbox including unchecked ones. Reject stale or foreign IDs.
            if (!$specs || count($values) !== count($specs) || array_diff($specs, array_keys($values))) {
                throw ValidationException::withMessages(['performed' => 'Check the machining operations. Reopen Part Processes.']);
            }
            $flags = array_map(fn ($value) => (bool) $value, $values);
            $count = count(array_filter($flags));
            if (!$count && $step->date_finish) {
                throw ValidationException::withMessages(['performed' => 'Machining has a recorded finish. Check which operations were performed.']);
            }
            $states['performed'][$id] = $flags;
            $states[$id] = match ($count) {
                0 => TdrScrap::state($step),
                count($specs) => 'Completed',
                default => 'Partially completed',
            };
        }

        $id = $data['process_id'] ?? null;
        $trigger = $rows->get($id);
        if ($trigger && self::machiningSpecs($trigger) && TdrScrap::state($trigger) === 'Cancelled'
            && !array_filter($states['performed'][$id] ?? [])) {
            throw ValidationException::withMessages(['performed' => 'Mark the machining work performed or choose another scrap basis.']);
        }

        // Sent/returned dates describe the entire Traveler. They cannot establish which steps ran.
        $groups = self::travelerGroups($steps);
        foreach ($data['traveler_performed'] ?? [] as $number => $values) {
            $group = $groups->get($number);
            if (!$group || count($values) !== $group->count() || array_diff($group->pluck('id')->all(), array_keys($values))) {
                throw ValidationException::withMessages(['traveler_performed' => 'Traveler operations changed. Reopen Part Processes.']);
            }
            $states['traveler_performed'][$number] = array_map(fn ($value) => (bool) $value, $values);
        }

        return $states;
    }

    public static function processLabel(TdrProcess $step, Tdr $part): string
    {
        return $step->processName?->labelForPart($part)
            ?? ($step->machiningWorkSteps->isNotEmpty() ? 'Machining' : 'Operation #'.$step->id);
    }

    public static function basis(Tdr $part, Collection $steps, array $data): array
    {
        $id = $data['process_id'] ?? null;
        $basis = $data['basis'] ?? 'process';
        if ($basis === 'process') {
            $step = $steps->firstWhere('id', $id);
            if (!$step || !self::eligible($step)) {
                throw ValidationException::withMessages(['process_id' => 'Select a started operation on this part or specify how the defect was found.']);
            }
            $label = self::processLabel($step, $part);
        } else {
            if ($id) {
                throw ValidationException::withMessages(['process_id' => 'A separate finding cannot be linked to an operation.']);
            }
            $label = $basis === 'other' ? trim($data['basis_detail'] ?? '') : (self::BASES[$basis] ?? null);
            if (blank($label)) {
                throw ValidationException::withMessages(['basis' => 'Specify how the defect was found.']);
            }
        }

        return ['basis' => $basis, 'basis_label' => $label, 'process_id' => $id ? (int) $id : null];
    }

    public static function snapshot(object $scrap, Collection $steps): array
    {
        $viaEc = self::viaEc($scrap);
        $step = $steps->firstWhere('id', $scrap->process_id);

        return [
            'basis' => $scrap->basis ?? ($viaEc ? 'ec' : 'process'),
            'basis_label' => $scrap->basis_label ?? ($viaEc ? 'Form 120' : ($step?->processName?->name ?? '—')),
            'process_id' => $scrap->process_id,
            'reason' => $scrap->reason,
            'description' => $scrap->description ?? null,
            'scrapped_on' => $scrap->scrapped_on,
        ];
    }

    /** Live notices, kept outside the editable WO notes and their formatting history. */
    public static function workorderNotes(Workorder $workorder): Collection
    {
        // A finding at inspection can have no process rows to display on Main.
        $notes = $workorder->tdrs()
            ->where('tdrs.result_status', Tdr::RESULT_SCRAPPED)
            ->join('tdr_scraps as s', 's.tdr_id', '=', 'tdrs.id')
            ->whereNull('s.undone_at')
            ->leftJoin('components as c', 'c.id', '=', 'tdrs.component_id')
            ->leftJoin('users as author', 'author.id', '=', 's.user_id')
            ->leftJoin('tdr_processes as step', 'step.id', '=', 's.process_id')
            ->leftJoin('process_names as operation', 'operation.id', '=', 'step.process_names_id')
            ->orderByDesc('s.scrapped_on')->orderByDesc('s.id')
            ->toBase()->get([
                'tdrs.id as tdr_id', 'tdrs.serial_number', 'tdrs.qty', 'tdrs.replaced_by_tdr_id',
                'c.name', 'c.part_number', 'author.name as author', 'operation.name as operation',
                's.id', 's.process_id', 's.ec_register_entry_id', 's.ec_register_revision_id', 's.replacement_id',
                's.basis_label', 's.decision_source', 's.scrapped_on', 's.reason', 's.description', 's.process_states',
            ])->unique('tdr_id');

        $ids = $notes->pluck('ec_register_entry_id')->filter();
        if ($ids->isEmpty()) return $notes;

        // Sec numbers can be reused. Never infer the decision from the latest EC or revision.
        $entries = EcRegisterEntry::visible()->where('workorder_id', $workorder->id)->where('type', 'CONC')
            ->whereKey($ids->all())->with([
                'tdrProcess.ecRepairLinks', 'tdrProcess.ecSourceSpecification', 'tdrProcess.ecSourceMachining',
                'orderNewEvent', 'revisions:id,entry_id,number',
            ])->get()->keyBy('id');
        foreach ($notes as $notice) {
            $entry = $entries->get($notice->ec_register_entry_id);
            if (!$entry || $entry->tdr_process_id !== $notice->process_id || $entry->tdrProcess?->tdrs_id !== $notice->tdr_id) continue;
            $revision = $notice->ec_register_revision_id !== null ? $entry->revisions->find($notice->ec_register_revision_id) : null;
            if ($notice->ec_register_revision_id !== null && !$revision) continue;

            $notice->repair = implode(' / ', $entry->relatedRepairLines());
            $notice->ec_reference = ($entry->form_line ? 'EC Sec '.$entry->form_line : 'EC')
                .' · '.($revision ? 'Rev. '.$revision->number : 'Original');
        }

        return $notes;
    }

    public static function logCards(Tdr $part, Collection $steps, User $actor, string $action, array $details, ?int $except = null): void
    {
        EcRegisterEntry::where('workorder_id', $part->workorder_id)->where('type', 'CONC')
            ->whereIn('tdr_process_id', $steps->pluck('id'))
            ->when($except, fn ($query) => $query->whereKeyNot($except))
            ->get()->each(fn ($card) => $card->recordEvent($action, $details, $actor));
    }

    public function edit(Tdr $part, User $actor, array $data): void
    {
        DB::transaction(function () use ($part, $actor, $data) {
            $wo = Workorder::lockForUpdate()->findOrFail($part->workorder_id);
            $part = $wo->tdrs()->lockForUpdate()->findOrFail($part->id);
            $scrap = DB::table('tdr_scraps')->where('tdr_id', $part->id)->whereNull('undone_at')
                ->latest('id')->lockForUpdate()->first();
            abort_unless($part->isScrapped() && $scrap && $scrap->id === (int) $data['scrap_id'], 409,
                'The scrap record changed. Reopen Part Processes.');
            abort_unless(self::canEdit($actor, $scrap, $wo), 403);
            abort_if($wo->done_at || $wo->is_draft, 409, 'This work order is not open.');
            $history = json_decode($scrap->edit_history ?? '[]', true, 512, JSON_THROW_ON_ERROR);
            abort_if(count($history) !== (int) $data['version'], 409, 'Another user edited this record. Reopen Part Processes.');

            $steps = $part->tdrProcesses()->with(['machiningWorkSteps', 'processName'])->lockForUpdate()->get();
            $before = self::snapshot($scrap, $steps);
            if (self::viaEc($scrap) && (isset($data['basis']) || isset($data['process_id']))) {
                throw ValidationException::withMessages(['basis' => 'A Form 120 decision cannot be reassigned.']);
            }
            $basis = isset($data['basis']) || isset($data['process_id']) ? self::basis($part, $steps, $data) : [];
            $after = $basis + [
                'reason' => $data['scrap_reason'],
                'description' => array_key_exists('description', $data) ? $data['description'] : $before['description'],
                'scrapped_on' => $data['scrapped_on'] ?? $before['scrapped_on'],
            ] + $before;
            $states = json_decode($scrap->process_states, true, 512, JSON_THROW_ON_ERROR);
            $updated = self::withPerformed($states, $steps, $data + $after);
            $part->setRelation('workorder', $wo);
            $decision = TdrScrapOrder::revise($wo, $part, $scrap, $data);
            if (!$decision && $before == $after && $states == $updated) {
                return;
            }
            $changes = ['before' => $before, 'after' => $after];
            if ($decision) {
                $changes['decision'] = $decision;
            }
            $update = $after;
            if ($states != $updated) {
                $update['process_states'] = json_encode($updated, JSON_THROW_ON_ERROR);
                foreach (['performed', 'traveler_performed'] as $key) {
                    if (($states[$key] ?? []) != ($updated[$key] ?? [])) {
                        $changes[$key] = ['before' => $states[$key] ?? [], 'after' => $updated[$key] ?? []];
                    }
                }
            }
            $history[] = ['user_id' => $actor->id, 'actor' => $actor->name, 'at' => now()->toIso8601String()] + $changes;
            DB::table('tdr_scraps')->where('id', $scrap->id)->update($update + [
                'edit_history' => json_encode($history, JSON_THROW_ON_ERROR),
            ]);
            // The route, EC decision and original author are immutable here.
            if ($part->scrap_reason !== $after['reason']) {
                // A text correction must not trigger TdrObserver's rebuild of the four STD lists.
                $part->updateQuietly(['scrap_reason' => $after['reason']]);
            }
            $details = ['scrap_id' => $scrap->id, 'tdr_id' => $part->id, 'revision_id' => $scrap->ec_register_revision_id] + $changes;
            activity()->performedOn($part)->causedBy($actor)->withProperties($details)->log('scrap edited');
            self::logCards($part, $steps, $actor, 'Scrap edited', $details);
        }, 3);
    }
}
