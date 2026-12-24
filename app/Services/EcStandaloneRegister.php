<?php

namespace App\Services;

use App\Models\EcRegisterEntry;
use App\Models\Process;
use App\Models\ProcessName;
use App\Models\Tdr;
use App\Models\TdrProcess;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class EcStandaloneRegister
{
    private const RESTORABLE_FIELDS = [
        'process_names_id', 'processes', 'specification_descriptions', 'description', 'notes', 'sort_order',
        'ec_source_machining_id', 'ec_source_specification_id', 'repair_order', 'vendor_id', 'ignore_row',
        'date_start', 'date_finish', 'date_promise', 'date_start_user_id', 'date_start_user', 'date_finish_user_id', 'date_finish_user',
    ];

    /** Called under the Form #120 line lock in the transaction creating the EC process. */
    public function createDraft(TdrProcess $process, Tdr $tdr, ?User $actor): void
    {
        $workorder = $tdr->workorder;
        if (!$workorder || $workorder->is_draft
            || EcRegisterEntry::withTrashed()->where('tdr_process_id', $process->id)->exists()) {
            return;
        }

        $fields = EcWorkorderFields::forWorkorder($workorder, $tdr);
        $fields['description'] ??= '';
        $entry = EcRegisterEntry::create($fields + [
            'workorder_id' => $workorder->id,
            'workorder_number' => 'W '.$workorder->number,
            'tdr_process_id' => $process->id,
            'affected_serial_number' => EcRegisterEntry::knownSerial($tdr->serial_number),
            'form_line' => EcRegisterEntry::nextFormLine('CONC'),
            'type' => 'CONC',
            'status' => 'draft',
            'notes' => $process->notes,
            'version' => 1,
        ]);
        $entry->recordEvent('Created', $entry->getAttributes() + ['source' => EcRegisterEntry::STANDALONE_SOURCE], $actor, 'EC process');
    }

    public static function isStandaloneProcess(TdrProcess $process): bool
    {
        return $process->standalone_ec_only && ProcessName::isExactEcName($process->processName?->identityName());
    }

    public function insertProcess(Tdr $tdr, array $attributes, ?TdrProcess $machining = null): TdrProcess
    {
        $rows = $tdr->tdrProcesses()->reorder()->orderBy('sort_order')->orderBy('id')->lockForUpdate()->get();
        $index = $rows->count();
        if ($machining) {
            $anchor = $rows->filter(fn ($row) => $row->id === $machining->id || $row->ec_source_machining_id === $machining->id
                || ($machining->in_traveler && $row->in_traveler && ($row->traveler_group ?: 1) === ($machining->traveler_group ?: 1)))->last();
            $index = $rows->search(fn ($row) => $row->id === $anchor->id) + 1;
        } elseif (isset($attributes['sort_order'])) {
            $index = $rows->search(fn ($row) => $row->sort_order >= $attributes['sort_order']);
            $index = $index === false ? $rows->count() : $index;
        }
        $attributes['sort_order'] = $index + 1;
        foreach ($rows as $position => $row) {
            $order = $position + ($position >= $index ? 2 : 1);
            if ((int) $row->sort_order !== $order) {
                TdrProcess::whereKey($row->id)->update(['sort_order' => $order]);
            }
        }

        return $tdr->tdrProcesses()->create($attributes + ['ec' => true, 'standalone_ec_only' => true]);
    }

    public function restoreProcess(EcRegisterEntry $entry, array $snapshot, User $actor): TdrProcess
    {
        $this->requireManager($actor, 'restore');
        $tdr = Tdr::with('workorder')->lockForUpdate()->find($snapshot['tdrs_id'] ?? null);
        $fail = static fn (string $message) => ValidationException::withMessages(['actions' => $message]);
        if (!$tdr || $tdr->workorder_id !== $entry->workorder_id || !$tdr->workorder
            || $tdr->isScrapped() || $tdr->isOrderNew() || $tdr->workorder->done_at || $tdr->workorder->is_draft || $tdr->replaced_by_tdr_id
            || (string) $tdr->component_id !== (string) ($snapshot['component_id'] ?? null)
            || (string) $tdr->order_component_id !== (string) ($snapshot['order_component_id'] ?? null)
            || strcasecmp((string) EcRegisterEntry::knownSerial($tdr->serial_number),
                (string) EcRegisterEntry::knownSerial($snapshot['serial_number'] ?? null)) !== 0) {
            throw $fail('The original TDR part changed or is unavailable. Review the archived EC before restoring it.');
        }
        $source = $snapshot['ec_source_machining_id'] ?? null;
        $spec = $snapshot['ec_source_specification_id'] ?? null;
        $machining = $source ? $tdr->tdrProcesses()->with('processName')->lockForUpdate()->find($source) : null;
        $links = $snapshot['repair_links'] ?? [];
        $ids = $links ? array_column($links, 'specification_id') : array_filter([$spec]);
        if (($source || $spec || $links) && (!$machining || !$ids || !MachiningEcRequests::available($machining, $tdr)
            || array_diff($ids, TdrProcess::normalizeStoredProcessIds($machining->processes))
            || $machining->machiningEcRequests()->with('ecRepairLinks')->get()
                ->contains(fn ($ec) => array_intersect($ids, $ec->ecRepairIds()) !== []))) {
            throw $fail('The original repair is missing or already has an EC request. Review it in TDR before restoring.');
        }
        if (!ProcessName::whereKey($snapshot['process_names_id'] ?? null)->whereIdentityName('EC')->exists()) {
            throw $fail('The EC process type is unavailable.');
        }

        $process = $this->insertProcess($tdr, array_intersect_key($snapshot, array_flip(self::RESTORABLE_FIELDS)), $machining);
        $process->ecRepairLinks()->createMany($links);

        return $process;
    }

    /** The caller holds the TDR and process locks during removal. */
    public function archiveDraftFromTdr(TdrProcess $process, ?User $actor, bool $fromMachining = false): void
    {
        if (!self::isStandaloneProcess($process)) {
            return;
        }

        if ($process->ec_source_machining_id && !$fromMachining) {
            throw ValidationException::withMessages(['rows' => 'To cancel this request, open Edit Machining for the repair.']);
        }

        $entry = EcRegisterEntry::query()->where('tdr_process_id', $process->id)->managedByStandaloneEc()->lockForUpdate()->first();
        if (!$entry) {
            if ($fromMachining) {
                throw ValidationException::withMessages(['rows' => 'To change this EC request, contact a manager or administrator.']);
            }
            return;
        }

        if (!$this->canCancelDraft($entry)) {
            throw ValidationException::withMessages(['rows' => 'To change this EC request, contact a manager or administrator.']);
        }

        $this->archive($entry, $actor, $fromMachining ? 'machining' : 'tdr', $process);
    }

    public function canCancelDraft(EcRegisterEntry $entry): bool
    {
        return $entry->status === 'draft' && $entry->ec_fee === null && blank($entry->notes) && blank($entry->approval_number)
            && !$entry->sent_on && !$entry->issue_date && !$entry->received_on && !$entry->approval_choice
            && !$entry->documents()->exists() && !$entry->revisions()->withTrashed()->exists()
            && !$entry->events()->whereNotIn('action', ['Created', 'Deleted', 'Restored'])->exists();
    }

    /** TDR part removal may delete its processes through foreign-key cascades. */
    public function archiveDraftsBeforePartRemoval(array $tdrIds, ?User $actor): void
    {
        $parts = Tdr::whereKey($tdrIds)->orderBy('id')->lockForUpdate()->get();
        foreach ($parts as $part) {
            $part->assertActiveRoute();
            if ($part->replacesScrapTdr()->exists()) {
                throw ValidationException::withMessages(['part' => 'This replacement belongs to a scrapped part.']);
            }
            if (!$part->usesStandaloneEc() && $part->tdrProcesses()
                ->whereHas('processName', fn ($q) => $q->whereIdentityName('Machining (EC)'))->exists()) {
                // A legacy WO-level card can cover more than one part. Resolve its link before deleting a candidate.
                $shared = EcRegisterEntry::where('workorder_id', $part->workorder_id)->whereNull('tdr_process_id')
                    ->managedByMachining()->forActiveRoutes()->lockForUpdate()->get();
                if ($shared->contains(fn ($entry) => !$this->canCancelDraft($entry))) {
                    throw ValidationException::withMessages(['part' => 'Please contact your manager or administrator.']);
                }
            }
        }
        $processes = TdrProcess::whereIn('tdrs_id', $tdrIds)->where('standalone_ec_only', true)
            ->whereHas('processName', fn ($query) => $query->whereIdentityName('EC'))
            ->with('processName')->orderBy('id')->lockForUpdate()->get();
        foreach ($processes as $process) {
            $this->archiveDraftFromTdr($process, $actor);
        }
        // Also guard imported/legacy links, including mass deletion through a parent FK.
        if (EcRegisterEntry::whereIn('tdr_process_id', TdrProcess::whereIn('tdrs_id', $tdrIds)->select('id'))
            ->forActiveRoutes()->lockForUpdate()->first()) {
            throw ValidationException::withMessages(['rows' => 'Please contact your manager or administrator.']);
        }
    }

    public function archiveFromRegister(int $id, int $version, bool $removeProcess, User $actor): void
    {
        DB::transaction(function () use ($id, $version, $removeProcess, $actor): void {
            $query = EcRegisterEntry::withTrashed()->visible()->withExists(['events as standalone_managed' => EcRegisterEntry::standaloneCreationEvent(...)]);
            $snapshot = (clone $query)->findOrFail($id);
            if ($snapshot->trashed()) {
                return;
            }

            $process = $snapshot->standalone_managed && $snapshot->tdr_process_id
                ? $this->lockProcessForArchive($snapshot, $removeProcess, $actor) : null;
            $entry = $query->lockForUpdate()->findOrFail($id);
            if ($entry->trashed()) {
                return;
            }
            if ($entry->tdrProcess?->tdrs_id) {
                EcRepairHold::assertReleased($entry->tdrProcess->tdrs_id);
            }
            if ($entry->tdrProcess?->tdr?->isScrapped()) {
                throw ValidationException::withMessages(['entry' => 'This concession belongs to the scrap history.']);
            }
            if ($entry->orderNewEvent()->exists()) {
                throw ValidationException::withMessages(['entry' => 'This concession is part of the Order New history and must be kept.']);
            }
            if ($entry->version !== $version || $entry->tdr_process_id !== $snapshot->tdr_process_id
                || ($removeProcess && !$process)) {
                throw ValidationException::withMessages(['version' => 'This record changed. Reload the worksheet before deleting it.']);
            }
            if ($entry->revisions()->exists()) {
                throw ValidationException::withMessages(['entry' => 'This concession has a revision history.']);
            }
            if ($entry->standalone_managed) {
                $this->requireManager($actor);
                if ($this->hasCorrespondence($entry)) {
                    throw ValidationException::withMessages(['entry' => 'This concession has a submission or response history and must be kept.']);
                }
            }

            $this->archive($entry, $actor, 'form120', $process);
            if ($process && !$process->delete()) {
                throw ValidationException::withMessages(['entry' => 'The linked EC process could not be removed.']);
            }
        }, 3);
    }

    private function lockProcessForArchive(EcRegisterEntry $entry, bool $confirmed, User $actor): TdrProcess
    {
        $this->requireManager($actor);
        if (!$confirmed) {
            throw ValidationException::withMessages(['entry' => 'Confirm removing the linked EC from TDR as well. Reload the worksheet and try again.']);
        }

        $tdrId = TdrProcess::whereKey($entry->tdr_process_id)->value('tdrs_id');
        $tdr = Tdr::whereKey($tdrId)->lockForUpdate()->first();
        $process = $tdr?->tdrProcesses()->whereKey($entry->tdr_process_id)->lockForUpdate()->first();
        if (!$process || $tdr->isScrapped() || $tdr->workorder_id !== $entry->workorder_id || !self::isStandaloneProcess($process)) {
            throw ValidationException::withMessages(['entry' => 'The linked process cannot be removed from this work order. Review it in TDR.']);
        }
        if ($process->in_traveler) {
            throw ValidationException::withMessages(['entry' => 'Remove the EC from its Traveler group before archiving it.']);
        }

        return $process;
    }

    private function requireManager(User $actor, string $action = 'archive'): void
    {
        abort_unless($actor->can('ec.access') && ($actor->isSystemAdmin() || $actor->roleIs(['Admin', 'Manager'])), 403,
            "Only an Admin or Manager with EC access can {$action} this EC.");
    }

    public function hasCorrespondence(EcRegisterEntry $entry): bool
    {
        $hasDatesOrStatus = static fn (array $values): bool => !empty($values['sent_on']) || !empty($values['received_on'])
            || !empty($values['issue_date']) || in_array($values['status'] ?? null, ['sent', 'approved', 'rejected'], true);

        return $hasDatesOrStatus($entry->getAttributes())
            || $entry->revisions()->withTrashed()->where(fn ($query) => $query->whereNotNull('sent_on')
                ->orWhereNotNull('received_on')->orWhereNotNull('issue_date'))->exists()
            || $entry->events()->whereIn('action', ['Created', 'Updated', 'Revision created', 'Revision updated'])->get()->contains(
                fn ($event) => $hasDatesOrStatus($event->details['fields'] ?? $event->details['after'] ?? $event->details ?? [])
                    || $hasDatesOrStatus($event->details['before'] ?? [])
            );
    }

    private function archive(EcRegisterEntry $entry, ?User $actor, string $via, ?TdrProcess $process = null): void
    {
        EcOemCorrection::guardHistory($entry);
        $snapshot = $process?->only(['tdrs_id', ...self::RESTORABLE_FIELDS]);
        if ($snapshot !== null) {
            $snapshot += $process->tdr->only(['component_id', 'order_component_id', 'serial_number']);
            if ($process->ec_source_machining_id && $process->ecRepairLinks->isNotEmpty()) {
                $snapshot['repair_links'] = $process->ecRepairLinks
                    ->map(fn ($link) => $link->only(['specification_id', 'position', 'repair_name', 'repair_description']))->all();
                $snapshot['repair'] = implode(' / ', $process->ecRepairLines());
            } elseif ($process->ec_source_specification_id) {
                $snapshot['repair'] = Process::whereKey($process->ec_source_specification_id)->value('process');
            }
        }
        $entry->recordEvent('Deleted', $entry->only(['version', 'form_line', 'workorder_id', 'tdr_process_id', 'approval_number'])
            + ['via' => $via, 'process_snapshot' => $snapshot], $actor);
        $entry->tdr_process_id = null;
        $entry->version++;
        $entry->save();
        if (!$entry->delete()) {
            throw ValidationException::withMessages(['entry' => 'The EC card could not be archived.']);
        }
    }
}
