<?php

namespace App\Services;

use App\Models\EcRegisterEntry;
use App\Models\Tdr;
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
        $active = EcRegisterEntry::query()->visible()->forActiveRoutes()->where('type', 'CONC')
            ->whereDoesntHave('tdrProcess.tdr', fn ($part) => $part->where('result_status', Tdr::RESULT_SCRAPPED))->get();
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
            $serial = EcRegisterEntry::knownSerial($tdr->serial_number);
            $woRecords = $byId->get($wo->id, collect())
                ->concat($byNumber->get(EcWorkbookComparison::workorderNumber($wo->number), collect()));
            $openRecords = $woRecords->reject(fn ($entry) => $entry->trashed());
            $partRecords = $openRecords->filter(fn ($entry) => $this->samePart($entry, $part?->part_number));
            $compatibleRecords = $partRecords->filter(fn ($entry) => $this->compatibleSerial($entry, $serial));

            foreach ($this->candidates($partSteps) as $candidate) {
                $linked = $openRecords->whereIn('tdr_process_id', $candidate['ids']);
                $removed = $woRecords->contains(function ($entry) use ($candidate, $part, $serial) {
                    if (!$entry->trashed()) {
                        return false;
                    }
                    $sourceId = $this->originalSource($entry);

                    return $sourceId ? in_array($sourceId, $candidate['ids'], true)
                        : $this->compatibleSerial($entry, $serial)
                            && (!$entry->affected_part_number || $this->samePart($entry, $part?->part_number));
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
                $linkable = $linked->isEmpty() ? $compatibleRecords->whereNull('tdr_process_id') : collect();
                $serialMatches = $serial === null ? collect() : $linkable->filter(
                    fn ($entry) => EcRegisterEntry::knownSerial($entry->affected_serial_number) !== null
                );
                $reviewReason = $status === 'Review link' ? match (true) {
                    $linked->isNotEmpty() => 'multiple_links',
                    $linkable->isNotEmpty() => 'linkable',
                    $compatibleRecords->isNotEmpty() => 'assigned_elsewhere',
                    $partRecords->isNotEmpty() => 'serial_mismatch',
                    default => 'no_part_match',
                } : null;
                $rows->push([
                    'wo' => $wo, 'tdr' => $tdr, 'part' => $part, 'number' => 'W '.$wo->number, 'sort_number' => (int) $wo->number,
                    'part_number' => $part?->part_number, 'serial_number' => $serial,
                    'description' => $part?->name, 'process' => $candidate['label'], 'status' => $status,
                    'candidate_id' => $candidate['source_id'], 'archive' => null,
                    'records' => $status === 'Linked' ? $linked : $partRecords->concat($linked)->unique('id'),
                    'can_create' => $linked->isEmpty() && !$removed,
                    'linkable' => $linkable, 'serial_matches' => $serialMatches,
                    'review_reason' => $reviewReason, 'has_removed_match' => $removed,
                ]);
            }
        }

        foreach ($archive as $entry) {
            $rows->push([
                'wo' => $entry->workorder, 'part' => null,
                'number' => $entry->workorder ? 'W '.$entry->workorder->number : $entry->workorder_number,
                'sort_number' => (int) ($entry->workorder?->number ?? EcWorkbookComparison::workorderNumber($entry->workorder_number)),
                'part_number' => $entry->affected_part_number, 'description' => $entry->description,
                'serial_number' => EcRegisterEntry::knownSerial($entry->affected_serial_number),
                'process' => 'Archived EC record', 'status' => 'Previously removed',
                'candidate_id' => null, 'archive' => $entry, 'records' => collect([$entry]),
            ]);
        }

        // A serial identifies a physical part. The same card may still fit several EC operations on it.
        $matchCounts = $rows->flatMap(fn ($row) => $row['serial_matches'] ?? [])->countBy('id');

        return $rows->map(function (array $row) use ($matchCounts): array {
            $matches = $row['serial_matches'] ?? collect();
            $match = $matches->count() === 1 ? $matches->first() : null;
            $row['exact_match'] = $match && $matchCounts->get($match->id) === 1 ? $match : null;
            unset($row['serial_matches']);

            return $row;
        })->sortBy([['sort_number', 'desc'], ['status', 'asc']])->values();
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
            ->whereDoesntHave('tdr', fn ($part) => $part->where('result_status', Tdr::RESULT_SCRAPPED))
            ->where(fn ($query) => $query->whereNull('ignore_row')->orWhere('ignore_row', false))
            ->whereHas('processName', fn ($query) => $query->whereIdentityNames(self::IDENTITIES))
            ->whereHas('tdr.workorder', fn ($query) => $query->whereNull('done_at')->where('is_draft', false));
    }

    private function samePart(EcRegisterEntry $entry, ?string $number): bool
    {
        return $number !== null && trim($number) !== ''
            && strcasecmp(trim((string) $entry->affected_part_number), trim($number)) === 0;
    }

    private function compatibleSerial(EcRegisterEntry $entry, ?string $serial): bool
    {
        $recorded = EcRegisterEntry::knownSerial($entry->affected_serial_number);

        return $serial === null || $recorded === null || strcasecmp($recorded, $serial) === 0;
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
            $restoreIds = collect($actions)->where('action', 'restore')->pluck('entry_id')->all();
            $partIds = TdrProcess::whereKey($processIds->all())->pluck('tdrs_id')->concat(
                EcRegisterEntry::onlyTrashed()->whereKey($restoreIds)->with('latestDeletion')->get()
                    ->map(fn ($entry) => $entry->latestDeletion?->details['process_snapshot']['tdrs_id'] ?? null)->filter()
            )->unique()->values()->all();
            Tdr::whereKey($partIds)->orderBy('id')->lockForUpdate()->get();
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
            'affected_serial_number' => $row['serial_number'],
            'type' => 'CONC', 'status' => 'draft', 'version' => 1,
        ]);
        $entry->recordEvent('Created', $entry->getAttributes() + ['source' => self::SOURCE], $actor);

        return $entry;
    }

    private function link(array $row, array $action, User $actor): EcRegisterEntry
    {
        $exact = $row['exact_match'];
        if ($row['status'] !== 'Review link' || !$row['linkable']->contains('id', $action['entry_id'])
            || ($exact && $exact->id !== $action['entry_id'])) {
            $this->stale();
        }
        $entry = EcRegisterEntry::query()->visible()->forActiveRoutes()->lockForUpdate()->find($action['entry_id']);
        if (!$entry || $entry->tdr_process_id !== null || $entry->version !== $action['version']) {
            $this->stale();
        }
        $this->assertSourceAvailable($row['candidate_id']);
        $linkFields = ['workorder_id', 'tdr_process_id', 'affected_serial_number'];
        $before = $entry->only($linkFields);
        $entry->workorder_id = $row['wo']->id;
        $entry->tdr_process_id = $row['candidate_id'];
        $entry->affected_serial_number = EcRegisterEntry::knownSerial($entry->affected_serial_number) ?? $row['serial_number'];
        $entry->version++;
        $entry->save();
        $entry->recordEvent('Updated', [
            'source' => self::SOURCE, 'before' => $before, 'after' => $entry->only($linkFields),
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
        $snapshot = $entry->latestDeletion?->details['process_snapshot'] ?? null;
        $entry->tdr_process_id = null;
        if (is_array($snapshot)) {
            $entry->tdr_process_id = app(EcStandaloneRegister::class)->restoreProcess($entry, $snapshot, $actor)->id;
        } elseif ($sourceId && TdrProcess::query()->whereKey($sourceId)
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
