<?php

namespace App\Services;

use App\Models\ProcessName;
use App\Models\TdrProcess;
use Closure;
use Illuminate\Support\Collection;

class QuantumRoMatrix
{
    public function build(Collection $lines, ?Collection $tdrs = null, ?Collection $ecEntries = null): array
    {
        $normalize = static fn ($value) => preg_replace('/\s+/', '', strtoupper(trim((string) $value)));
        $tdrs ??= collect();
        $ecByProcess = $this->ecEntriesByProcess($tdrs, $ecEntries ?? collect(), $normalize);
        $notRequired = $ecByProcess->filter(fn ($entry) => $entry->approvalNotRequired());
        $processes = ProcessName::query()->inSpFormOrder()->get();
        $codes = $processes->filter(fn ($process) => trim((string) $process->code) !== '')
            ->groupBy(fn ($process) => $normalize($process->code));
        $columns = [];
        $rows = [];
        $targetParts = [];
        foreach ($tdrs as $tdr) {
            if (! $tdr->component) continue;
            foreach ($tdr->tdrProcesses as $process) {
                $targetParts[$process->id] = [
                    'pn' => $tdr->component->part_number, 'serial' => $tdr->serial_number,
                    'description' => $tdr->component->name,
                ];
            }
        }
        $lineParts = [];
        foreach ($lines as $line) {
            $part = [
                'pn' => $line->pn, 'serial' => $line->serial_number, 'description' => $line->description,
            ];
            // A missing source serial can be resolved by an explicit applied
            // TDR target in this WO, never by P/N alone or conflicting serials.
            if ($line->apply_status === 'applied' && $normalize($line->serial_number) === '') {
                $targets = collect($line->applied_targets ?? []);
                if ($targets->isEmpty() && $line->applied_target_table) {
                    $targets = collect([['table' => $line->applied_target_table, 'id' => $line->applied_target_id]]);
                }
                $targets = $targets->where('table', 'tdr_processes');
                $parts = $targets->map(fn ($target) => $targetParts[$target['id'] ?? 0] ?? null);
                if ($parts->isNotEmpty() && $parts->every(fn ($p) => $p && $normalize($p['pn']) === $normalize($line->pn))) {
                    $identities = $parts->unique(fn ($p) => json_encode([$normalize($p['pn']), $normalize($p['serial'])]));
                    if ($identities->count() === 1) $part = $identities->first();
                }
            }
            $columnKey = json_encode([$normalize($part['pn']), $normalize($part['serial'])]);
            $lineParts[spl_object_id($line)] = $columnKey;
            $columns[$columnKey] ??= $part;
            $ref = $normalize($line->bom_ref);
            $matches = $codes->get($ref, collect());
            $label = $ref === '' ? 'Unspecified process' : 'REF ' . $ref;
            $order = 10000;
            if (preg_match('/^T(\d*)$/', $ref, $traveler) && (int) ($traveler[1] ?: 1) > 0) {
                $label = 'Traveler ' . (int) ($traveler[1] ?: 1);
                $order = 9000;
            } elseif ($matches->count() === 1) {
                $process = $matches->first();
                $label = $process->name;
                $order = $processes->search(fn ($item) => $item->id === $process->id);
            }
            $rows[$ref] ??= ['label' => $label, 'ref' => $ref, 'order' => $order, 'cells' => []];
            // Keep every source detail and its own dates within the cell.
            $rows[$ref]['cells'][$columnKey][] = $line;
        }

        $completion = [];
        foreach ($lines as $line) {
            $key = $lineParts[spl_object_id($line)];
            $completion[$key][] = ! empty($line->returned_date);
        }
        $isEc = static fn (TdrProcess $process) => ProcessName::isExactEcName($process->processName->identityName());
        $isRil = static fn (TdrProcess $process) => ProcessName::normalizedNameKey($process->processName->identityName()) === 'ril';
        $concessionSlots = [];
        foreach ($tdrs as $tdr) {
            $part = $tdr->component;
            if (! $part) continue;
            // Use the same visible process scope and grouping as Parts / Processes.
            $visible = $tdr->tdrProcesses->filter(fn ($p) => $p->processName
                && ProcessName::normalizedNameKey($p->processName->identityName()) !== 'inspect'
                && $p->processName->show_in_process_picker !== false && ! $p->ignore_row)
                ->sortBy([['sort_order', 'asc'], ['id', 'asc']]);
            if ($visible->isEmpty()) continue;
            $machiningNotRequired = $this->machiningNotRequired($visible, $notRequired);
            $groups = [];
            foreach ($visible as $step) {
                $processKey = 'process:'.$step->id;
                $groupKey = $step->in_traveler && ! $ecByProcess->has($step->id)
                    ? 'traveler:'.(int) ($step->traveler_group ?: 1) : $processKey;
                // Preserve the Traveler's place when a separately displayed approval is its first member.
                $groups[$groupKey] ??= [];
                $displayKey = $isEc($step) || $isRil($step) ? $processKey : $groupKey;
                $groups[$displayKey][] = $step;
            }
            $key = json_encode([$normalize($part->part_number), $normalize($tdr->serial_number)]);
            $columns[$key] ??= ['pn' => $part->part_number, 'serial' => $tdr->serial_number, 'description' => $part->name];
            $position = 0;
            foreach ($groups as $members) {
                if ($members === []) continue;
                $group = collect($members);
                $leader = $group->first();
                $isApproval = $isEc($leader);
                $isRilRow = $isRil($leader);
                $process = $leader->processName;
                $ref = $normalize($process->code);
                $order = $processes->search(fn ($p) => $p->id === $process->id);
                $rowKey = 'process:'.$process->id;
                $label = $process->name;
                if ($leader->in_traveler && ! $isApproval && ! $isRilRow) {
                    $groupNumber = (int) ($leader->traveler_group ?: 1);
                    $ref = 'T'.$groupNumber;
                    $rowKey = $groupNumber === 1 && isset($rows['T']) ? 'T' : $ref;
                    $label = 'Traveler '.$groupNumber;
                    $order = 9000;
                } elseif ($ref !== '' && $codes->get($ref, collect())->count() === 1) {
                    $rowKey = $ref;
                }
                if ($isApproval) {
                    $ec = $ecByProcess->get($leader->id);
                    $waived = $notRequired->has($leader->id);
                    $revisions = $ec?->relationLoaded('revisions') ? $ec->revisions : collect();
                    $waiting = $revisions->contains(fn ($revision) => $revision->sent_on && !$revision->received_on);
                    $received = $ec && ($ec->received_on !== null || $ec->issue_date !== null);
                    $completion[$key][] = $ec ? !$waiting && ($waived || $received) : ! empty($leader->date_finish);
                    $slot = ($concessionSlots[$key][$rowKey] ?? 0) + 1;
                    $concessionSlots[$key][$rowKey] = $slot;
                    if ($slot > 1) {
                        $rowKey .= ':concession:'.$slot;
                        $label .= ' '.$slot;
                    }
                    $rows[$rowKey] ??= ['label' => $label, 'ref' => $ref, 'order' => $order === false ? 10000 : $order, 'cells' => []];
                    if ($ec && ($waived || $ec->sent_on || $received || $revisions->isNotEmpty())) {
                        $rows[$rowKey]['ec'][$key][] = ['entry' => $ec, 'notRequired' => $waived, 'process' => 'EC',
                            'revisions' => $revisions];
                    }
                    continue;
                }

                if (! $isRilRow) $position++;
                $finished = $group->every(fn ($p) => ! empty($p->date_finish));
                $completion[$key][] = $finished;
                $pending = ! $finished && ! $group->contains(fn ($p) => ! empty($p->date_start) || trim((string) $p->repair_order) !== '');
                // AT is a local operation, so it has no Quantum RO source line.
                // A dated blank-RO operation without a vendor is also local,
                // unless this exact part/process already has a Quantum RO.
                $hasSource = ! empty($rows[$rowKey]['cells'][$key]);
                $internal = $group->filter(function ($p) use ($normalize, $hasSource) {
                    $ro = $normalize($p->repair_order);
                    return $ro === 'AT' || ($ro === '' && ! $p->vendor_id && ! $hasSource
                        && (! empty($p->date_start) || ! empty($p->date_finish)));
                });
                foreach ($machiningNotRequired->only($group->pluck('id')->all())->unique('id') as $entry) {
                    $rows[$rowKey] ??= ['label' => $label, 'ref' => $ref, 'order' => $order === false ? 10000 : $order, 'cells' => []];
                    $rows[$rowKey]['ec'][$key][] = ['entry' => $entry, 'notRequired' => true, 'process' => 'Machining (EC)'];
                }
                if (! $isRilRow && ! $pending && $internal->isEmpty()) continue;
                $rows[$rowKey] ??= ['label' => $label, 'ref' => $ref, 'order' => $order === false ? 10000 : $order, 'cells' => []];
                if (! $isRilRow && $pending) $rows[$rowKey]['pending'][$key][] = $position;
                foreach ($internal as $local) {
                    $rows[$rowKey]['internal'][$key][] = [
                        'process' => $local->processName->name,
                        'sent' => $local->date_start, 'returned' => $local->date_finish,
                    ];
                }
            }
        }
        foreach ($columns as $key => &$column) {
            $states = $completion[$key] ?? [];
            $column['complete'] = $states !== [] && ! in_array(false, $states, true);
        }
        unset($column);

        return ['columns' => $columns, 'rows' => collect($rows)->sortBy('order')->values()->all()];
    }

    private function machiningNotRequired(Collection $steps, Collection $notRequired): Collection
    {
        $matches = collect();
        $companions = $steps->filter(fn ($step) => !$step->standalone_ec_only && ProcessName::isExactEcName($step->processName->identityName()));
        if ($notRequired->isEmpty() || $companions->isEmpty()) return $matches;

        foreach ($steps as $step) {
            if (TdrMachiningSelection::kind($step->processName) !== 'EC') continue;

            $specifications = TdrProcess::normalizeStoredProcessIds($step->processes);
            $linked = $companions->filter(fn ($ec) => array_intersect($specifications, TdrProcess::normalizeStoredProcessIds($ec->processes)) !== []);
            $entry = $linked->count() === 1 ? $notRequired->get($linked->first()->id) : null;
            if ($entry) {
                $matches->put($step->id, $entry);
            }
        }

        return $matches;
    }

    private function ecEntriesByProcess(Collection $tdrs, Collection $entries, Closure $normalize): Collection
    {
        if ($entries->isEmpty()) {
            return collect();
        }

        $ecProcesses = $tdrs->filter(fn ($tdr) => $tdr->component)->flatMap(fn ($tdr) => $tdr->tdrProcesses
            ->filter(fn ($process) => ProcessName::isExactEcName($process->processName?->identityName()))
            ->map(fn ($process) => ['id' => $process->id, 'pn' => $normalize($tdr->component->part_number)]));
        $linked = $entries->toBase()->whereNotNull('tdr_process_id')->keyBy('tdr_process_id')->only($ecProcesses->pluck('id')->all());
        $unlinked = $entries->whereNull('tdr_process_id')->groupBy(fn ($entry) => $normalize($entry->affected_part_number));
        $processesByPart = $ecProcesses->groupBy('pn');

        // Without a process link, the register has no serial number to distinguish EC steps.
        foreach ($processesByPart as $pn => $processes) {
            if ($processes->count() !== 1 || $linked->has($processes->first()['id'])) {
                continue;
            }

            $matches = $pn !== '' ? $unlinked->get($pn, collect()) : collect();
            if ($matches->isEmpty() && $entries->count() === 1 && $processesByPart->count() === 1) {
                $matches = $unlinked->get('', collect());
            }
            if ($matches->count() === 1) {
                $linked->put($processes->first()['id'], $matches->first());
            }
        }

        return $linked;
    }
}
