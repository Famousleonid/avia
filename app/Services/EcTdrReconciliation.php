<?php

namespace App\Services;

use App\Models\EcRegisterEntry;
use App\Models\TdrProcess;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

final class EcTdrReconciliation
{
    private const IDENTITIES = ['Machining (EC)', 'Machining(EC)', 'EC'];
    private const SOURCE = 'check_ec';

    public function hasReviewRows(): bool
    {
        return EcRegisterEntry::onlyTrashed()->visible()->exists()
            || $this->rows()->contains(fn ($row) => $row['status'] !== 'Linked');
    }

    public function rows(): Collection
    {
        $active = EcRegisterEntry::query()->visible()->where('type', 'CONC')->get();
        $archive = EcRegisterEntry::onlyTrashed()->visible()->with(['workorder', 'latestDeletion'])->latest('deleted_at')->get();
        $historical = $archive->where('type', 'CONC');
        $records = $active->concat($historical);
        $byId = $records->groupBy('workorder_id');
        $byNumber = $records->whereNull('workorder_id')
            ->groupBy(fn ($entry) => EcWorkbookComparison::workorderNumber($entry->workorder_number));
        $rows = collect();

        foreach ($this->processes()->with(['processName', 'tdr.component', 'tdr.orderComponent', 'tdr.workorder'])
            ->orderBy('id')->get()->groupBy('tdrs_id') as $partSteps) {
            $tdr = $partSteps->first()->tdr;
            $wo = $tdr->workorder;
            $part = $tdr->component ?? $tdr->orderComponent;
            $woRecords = $byId->get($wo->id, collect())
                ->concat($byNumber->get(EcWorkbookComparison::workorderNumber($wo->number), collect()));
            $openRecords = $woRecords->reject(fn ($entry) => $entry->trashed());
            $partRecords = $openRecords->filter(fn ($entry) => $this->samePart($entry, $part?->part_number));

            foreach ($this->candidates($partSteps) as $candidate) {
                $linked = $openRecords->whereIn('tdr_process_id', $candidate['ids']);
                $removed = $woRecords->contains(function ($entry) use ($candidate, $part) {
                    if (!$entry->trashed()) {
                        return false;
                    }
                    $sourceId = $this->originalSource($entry);

                    return $sourceId ? in_array($sourceId, $candidate['ids'], true)
                        : (!$entry->affected_part_number || $this->samePart($entry, $part?->part_number));
                });
                // Archived cards have their own rows, including when another active card exists on the WO.
                if ($openRecords->isEmpty() && $removed) {
                    continue;
                }
                $status = match (true) {
                    $linked->count() === 1 => 'Linked',
                    $openRecords->isNotEmpty() => 'Review link',
                    default => 'Missing',
                };
                $rows->push([
                    'wo' => $wo, 'tdr' => $tdr, 'part' => $part, 'number' => 'W '.$wo->number, 'sort_number' => (int) $wo->number,
                    'part_number' => $part?->part_number,
                    'description' => $part?->name, 'process' => $candidate['label'], 'status' => $status,
                    'candidate_id' => $candidate['source_id'], 'archive' => null,
                    'records' => $status === 'Linked' ? $linked : $partRecords->concat($linked)->unique('id'),
                    'can_create' => $linked->isEmpty() && !$removed,
                    'linkable' => $linked->isEmpty() ? $partRecords->whereNull('tdr_process_id') : collect(),
                ]);
            }
        }

        foreach ($archive as $entry) {
            $rows->push([
                'wo' => $entry->workorder, 'part' => null,
                'number' => $entry->workorder ? 'W '.$entry->workorder->number : $entry->workorder_number,
                'sort_number' => (int) ($entry->workorder?->number ?? EcWorkbookComparison::workorderNumber($entry->workorder_number)),
                'part_number' => $entry->affected_part_number, 'description' => $entry->description,
                'process' => 'Archived EC record', 'status' => 'Previously removed',
                'candidate_id' => null, 'archive' => $entry, 'records' => collect([$entry]),
            ]);
        }

        return $rows->sortBy([['sort_number', 'desc'], ['status', 'asc']])->values();
    }

    private function candidates(Collection $partSteps): Collection
    {
        $machining = $partSteps->reject(fn ($step) => $step->processName->identityName() === 'EC');
        $ec = $partSteps->diff($machining);
        $candidates = $ec->filter(fn ($step) => $step->standalone_ec_only || $machining->isEmpty())
            ->map(fn ($step) => ['label' => 'Standalone EC', 'ids' => [$step->id], 'source_id' => $step->id]);

        if ($machining->isNotEmpty()) {
            $companions = $ec->reject(fn ($step) => $step->standalone_ec_only);
            $candidates->prepend([
                'label' => $companions->isNotEmpty() ? 'Machining (EC) + EC' : 'Machining (EC)',
                'ids' => $machining->concat($companions)->pluck('id')->all(),
                'source_id' => ($companions->first() ?? $machining->first())->id,
            ]);
        }

        return $candidates;
    }

    private function processes(): Builder
    {
        return TdrProcess::query()
            ->where(fn ($query) => $query->whereNull('ignore_row')->orWhere('ignore_row', false))
            ->whereHas('processName', fn ($query) => $query->whereIdentityNames(self::IDENTITIES))
            ->whereHas('tdr.workorder', fn ($query) => $query->whereNull('done_at')->where('is_draft', false));
    }

    private function samePart(EcRegisterEntry $entry, ?string $number): bool
    {
        return $number !== null && trim($number) !== ''
            && strcasecmp(trim((string) $entry->affected_part_number), trim($number)) === 0;
    }

    private function originalSource(EcRegisterEntry $entry): ?int
    {
        $id = (int) ($entry->tdr_process_id ?? $entry->latestDeletion?->details['tdr_process_id'] ?? 0);

        return $id > 0 ? $id : null;
    }

    public function apply(array $actions, User $actor): array
    {
        return EcRegisterEntry::withFormLineLock(function () use ($actions, $actor) {
            $processIds = collect($actions)->where('action', '!=', 'restore')->pluck('process_id')->unique()->sort()->values();
            $locked = $this->processes()->whereKey($processIds->all())->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $rows = $processIds->isEmpty() ? collect() : $this->rows()->whereNotNull('candidate_id')->keyBy('candidate_id');
            $results = [];

            foreach ($actions as $action) {
                if ($action['action'] === 'restore') {
                    $entry = $this->restore($action, $actor);
                } else {
                    $row = $rows->get($action['process_id']);
                    if (!$row || !$locked->has($action['process_id'])) {
                        $this->stale();
                    }
                    $entry = $action['action'] === 'link'
                        ? $this->link($row, $action, $actor)
                        : $this->createDraft($row, $action, $actor);
                }

                $results[] = [
                    'id' => $entry->id, 'sec' => $entry->form_line,
                    'wo' => $entry->workorder_number, 'action' => $action['action'],
                ];
            }

            return $results;
        });
    }

    private function createDraft(array $row, array $action, User $actor): EcRegisterEntry
    {
        $expected = $action['action'] === 'create' ? 'Missing' : 'Review link';
        if (!$row['can_create'] || $row['status'] !== $expected) {
            $this->stale();
        }
        $this->assertSourceAvailable($row['candidate_id']);
        $fields = EcWorkorderFields::forWorkorder($row['wo'], $row['tdr']);
        $fields['description'] ??= '';
        $entry = EcRegisterEntry::create($fields + [
            'workorder_id' => $row['wo']->id, 'workorder_number' => $row['number'],
            'tdr_process_id' => $row['candidate_id'], 'form_line' => EcRegisterEntry::nextFormLine('CONC'),
            'type' => 'CONC', 'status' => 'draft', 'version' => 1,
        ]);
        $entry->recordEvent('Created', $entry->getAttributes() + ['source' => self::SOURCE], $actor);

        return $entry;
    }

    private function link(array $row, array $action, User $actor): EcRegisterEntry
    {
        if ($row['status'] !== 'Review link' || !$row['linkable']->contains('id', $action['entry_id'])) {
            $this->stale();
        }
        $entry = EcRegisterEntry::query()->visible()->lockForUpdate()->find($action['entry_id']);
        if (!$entry || $entry->tdr_process_id !== null || $entry->version !== $action['version']) {
            $this->stale();
        }
        $this->assertSourceAvailable($row['candidate_id']);
        $before = $entry->only(['workorder_id', 'tdr_process_id']);
        $entry->workorder_id = $row['wo']->id;
        $entry->tdr_process_id = $row['candidate_id'];
        $entry->version++;
        $entry->save();
        $entry->recordEvent('Updated', [
            'source' => self::SOURCE, 'before' => $before, 'after' => $entry->only(['workorder_id', 'tdr_process_id']),
        ], $actor);

        return $entry;
    }

    private function restore(array $action, User $actor): EcRegisterEntry
    {
        $entry = EcRegisterEntry::onlyTrashed()->visible()->with('latestDeletion')->lockForUpdate()->find($action['entry_id']);
        if (!$entry || $entry->version !== $action['version']) {
            $this->stale();
        }
        $originalSec = $entry->form_line;
        $sourceId = $this->originalSource($entry);
        $entry->tdr_process_id = null;
        if ($sourceId && TdrProcess::query()->whereKey($sourceId)
            ->whereHas('processName', fn ($query) => $query->whereIdentityNames(self::IDENTITIES))
            ->whereHas('tdr', fn ($query) => $query->where('workorder_id', $entry->workorder_id))
            ->lockForUpdate()->first()) {
            $this->assertSourceAvailable($sourceId, $entry->id);
            $entry->tdr_process_id = $sourceId;
        }
        if (!$entry->form_line || EcRegisterEntry::query()->visible()->where('type', $entry->type)
            ->where('form_line', $entry->form_line)->exists()) {
            $entry->form_line = EcRegisterEntry::nextFormLine($entry->type);
        }
        $entry->version++;
        $entry->restore();
        $entry->recordEvent('Restored', [
            'source' => self::SOURCE, 'previous_form_line' => $originalSec, 'form_line' => $entry->form_line,
            'tdr_process_id' => $entry->tdr_process_id,
        ], $actor);

        return $entry;
    }

    private function assertSourceAvailable(int $sourceId, ?int $except = null): void
    {
        if (EcRegisterEntry::withTrashed()->where('tdr_process_id', $sourceId)
            ->when($except, fn ($query) => $query->whereKeyNot($except))->exists()) {
            throw ValidationException::withMessages(['actions' => 'A selected process is already linked to an EC record. Review its register rows first.']);
        }
    }

    private function stale(): never
    {
        throw ValidationException::withMessages(['actions' => 'A selected row changed. Review the latest results and try again.']);
    }
}
