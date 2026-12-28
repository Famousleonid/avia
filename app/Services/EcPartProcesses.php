<?php

namespace App\Services;

use App\Models\{EcRegisterEntry, Process, ProcessName, Tdr, TdrProcess, Workorder};
use Illuminate\Support\Facades\DB;

/** Read the exact linked part. A dispatch and a performed operation are separate facts. */
final class EcPartProcesses
{
    public function linkProblem(EcRegisterEntry $card): ?string
    {
        if (!$card->workorder) {
            if (blank($card->workorder_number)) return 'No work order linked to this concession';
            if (preg_match('/^(?:WO?\s*)?(\d{1,12})$/iD', trim($card->workorder_number), $matches)
                && Workorder::where('number', (int) $matches[1])->exists()) {
                return 'No work order linked to this concession';
            }
            return 'Work order not found in AVIA';
        }
        if (!$card->tdr_process_id) return 'No part linked to this concession';
        $part = $card->tdrProcess?->tdr;
        if (!$part || !$this->matchesPart($card, $part)) return 'Part link requires verification';

        return null;
    }

    private function matchesPart(EcRegisterEntry $card, Tdr $part): bool
    {
        $serial = EcRegisterEntry::knownSerial($card->affected_serial_number);

        return $part->workorder_id === $card->workorder_id
            && (blank($card->affected_part_number) || strcasecmp(trim($card->affected_part_number), trim((string) $part->component?->part_number)) === 0)
            && (!$serial || strcasecmp($serial, trim((string) $part->serial_number)) === 0);
    }

    public function forCard(EcRegisterEntry $card): array
    {
        $part = $card->tdrProcess->tdr;
        $part->setRelation('workorder', $card->workorder);
        return $this->forPart($part, true, $card);
    }

    public function forPart(Tdr $part, bool $includeEc, ?EcRegisterEntry $card = null): array
    {
        $scrap = $part->isScrapped() ? DB::table('tdr_scraps')->where('tdr_id', $part->id)
            ->whereNull('undone_at')->latest('id')->first() : null;
        $states = json_decode($scrap->process_states ?? '{}', true) ?: [];
        $hold = $part->isScrapped() ? null : EcRepairHold::forPart($part->id);
        $steps = $part->tdrProcesses()->where(fn ($query) => $query->where('ignore_row', false)->orWhereNull('ignore_row'))
            ->with(['processName', 'vendor', 'ecRepairLinks', 'machiningWorkSteps'])
            ->orderBy('id')->get();
        $cards = collect();
        if ($includeEc) {
            $cards = EcRegisterEntry::visible()->where('workorder_id', $part->workorder_id)->where('type', 'CONC')
                ->whereIn('tdr_process_id', $steps->modelKeys())->with('revisions')->orderBy('form_line')->get()
                ->filter(fn ($entry) => $this->matchesPart($entry, $part))->values();
        }
        $ordinals = array_flip($cards->pluck('id')->all());
        $cards = $cards->groupBy('tdr_process_id');
        $ids = $steps->flatMap(fn ($step) => TdrProcess::normalizeStoredProcessIds($step->processes));
        $specs = Process::whereKey($ids->unique()->values()->all())->pluck('process', 'id');
        $ecRepairs = $steps->whereNotNull('ec_source_machining_id')->groupBy('ec_source_machining_id')
            ->map(fn ($requests) => $requests->flatMap(fn ($ec) => $ec->ecRepairIds()));

        // Preserve route order and repeated operations. EC correspondence never supplies Traveler dates.
        $groups = $steps->toBase()->groupBy(function ($step) {
            $separate = $step->processName?->hasIdentity('EC') || $step->processName?->hasIdentity('RIL');
            return $step->in_traveler && !$separate ? 'T'.($step->traveler_group ?: 1) : 'P'.$step->id;
        });
        $rows = [];
        foreach ($groups as $key => $members) {
            $number = str_starts_with($key, 'T') ? (int) substr($key, 1) : null;
            $flags = $number ? ($states['traveler_performed'][$number] ?? []) : [];
            $showPerformance = false;
            $leader = $members->first();
            $mixed = $number && $members->map(fn ($step) => [
                $step->repair_order, $step->vendor_id, $step->date_start?->toDateString(), $step->date_finish?->toDateString(),
            ])->unique()->count() > 1;
            if ($number) {
                $tracked = array_intersect_key($flags, array_flip($members->pluck('id')->all()));
                $basisStep = $scrap?->basis === 'process' ? $members->firstWhere('id', $scrap->process_id) : null;
                $showPerformance = $tracked || $basisStep;
                $rows[] = [
                    'name' => 'Traveler #'.$number, 'type' => 'traveler', 'traveler' => $number, 'specs' => [],
                    'scrapOperation' => $basisStep ? TdrScrapDetails::processLabel($basisStep, $part) : null,
                    'count' => count($tracked) === $members->count()
                        ? count(array_filter($tracked)).'/'.$members->count().' performed'
                        : $members->count().' '.($members->count() === 1 ? 'operation' : 'operations'),
                    'status' => $mixed ? 'Check dates / RO' : $this->status($leader, $part, $states, true),
                ] + $this->dispatch($mixed ? null : $leader);
            }
            foreach ($members as $step) {
                $ec = $step->processName?->hasIdentity('EC');
                if ($ec && !$includeEc) continue;
                $name = TdrScrapDetails::processLabel($step, $part);
                $isTrigger = $scrap && $scrap->process_id == $step->id;
                $status = $number && !$mixed ? null : $this->status($step, $part, $states, (bool) $number);
                $performed = $states['performed'][$step->id] ?? [];
                $lines = [];
                foreach (TdrProcess::normalizeStoredProcessIds($step->processes) as $id) {
                    $text = $specs->get($id) ?: 'Specification #'.$id;
                    if ($ecRepairs->get($step->id)?->contains($id)) $text .= ' (EC)';
                    if (ProcessName::isMachiningPrintedForm($step->processName)) {
                        $detail = $step->descriptionForSpecification((int) $id);
                        if (filled($detail)) $text .= ' · '.$detail;
                    }
                    $lines[] = ['text' => $text, 'performed' => $performed[$id] ?? null];
                }
                if ((!$lines || !ProcessName::isMachiningPrintedForm($step->processName)) && filled($step->description) && !$ec) {
                    $lines[] = ['text' => $step->description, 'performed' => null];
                }

                $linked = $cards->get($step->id, collect());
                if (!$ec || $linked->isEmpty()) {
                    $rows[] = [
                        'name' => $name, 'type' => $number ? 'member' : 'process', 'specs' => $lines,
                        'status' => $status, 'trigger' => $isTrigger,
                        'performed' => $number ? ($flags[$step->id] ?? null) : null,
                        'showPerformance' => $showPerformance,
                        'traveler' => $number,
                        'work' => $step->machiningWorkSteps->sortBy('step_index'),
                    ] + $this->dispatch($number && !$mixed ? null : $step);
                }
                foreach ($linked as $entry) {
                    foreach ([null, ...$entry->revisions->sortBy('number')] as $revision) {
                        $record = $revision ?? $entry;
                        $decision = EcScrap::denial($entry, $revision) ?? ($record->approval_choice['label'] ?? null)
                            ?? ($revision ? $revision->correspondenceLabel() : EcRegisterEntry::STATUSES[$entry->status] ?? '—');
                        if (!$revision && $part->isScrapped() && $entry->isUnsentDraft()) $decision = 'Cancelled';
                        $approval = trim((string) $record->approval_number);
                        $rows[] = [
                            'name' => 'EC · Sec '.$entry->form_line.' · '.($revision ? 'Rev. '.$revision->number : 'Original'),
                            'current' => $entry->is($card),
                            'approval' => EcRegisterEntry::legacyApprovalAction($approval) || strcasecmp($approval, $decision) === 0
                                ? null : $approval,
                            'ordinal' => count($ordinals) > 1 ? $ordinals[$entry->id] + 1 : null,
                            'issued' => $record->issue_date?->format('d/M/Y') ?: $record->issue_date_text,
                            'type' => 'ec', 'specs' => $ec ? $lines : [], 'status' => $decision,
                            'trigger' => $isTrigger && $scrap->ec_register_entry_id == $entry->id
                                && $scrap->ec_register_revision_id === $revision?->id,
                            'ro' => $ec ? $step->repair_order : null, 'vendor' => null,
                            'start' => $record->sent_on, 'finish' => $record->received_on,
                        ];
                    }
                }
            }
        }
        $open = collect($rows)->filter(fn ($row) => in_array($row['status'], ['Sent', 'In progress'], true)
            && $row['type'] !== 'ec');

        return compact('part', 'rows', 'open', 'scrap', 'hold');
    }

    private function dispatch(?TdrProcess $step): array
    {
        return [
            'ro' => $step?->repair_order, 'vendor' => $step?->vendor?->name,
            'start' => $step?->date_start, 'finish' => $step?->date_finish,
        ];
    }

    private function status(TdrProcess $step, Tdr $part, array $states, bool $traveler): string
    {
        $external = $traveler || $step->isExternalDispatch();
        if (!$traveler && isset($states['performed'][$step->id], $states[$step->id])) return $states[$step->id];
        if ($step->date_finish) return $external ? 'Returned' : 'Completed';
        if ($external && $step->date_start) return 'Sent';
        if ($part->isScrapped()) return ($states[$step->id] ?? null) === 'Awaiting return'
            ? 'No sent date' : ($states[$step->id] ?? '—');
        if ($step->date_start || $step->machiningWorkSteps->contains(fn ($work) => $work->date_start && !$work->date_finish)) {
            return 'In progress';
        }

        return $external ? 'Not sent' : 'Planned';
    }
}
