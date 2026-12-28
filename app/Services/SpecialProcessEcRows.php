<?php

namespace App\Services;

use App\Models\ProcessName;
use Illuminate\Support\Collection;

final class SpecialProcessEcRows
{
    public function forPages(Collection $chunks, Collection $tdrs, Collection $processNames): Collection
    {
        $tdrs = $tdrs->keyBy('id');
        $printed = $processNames->filter(fn ($name) => $name->id)->groupBy('id');

        return $chunks->map(function (Collection $chunk) use ($tdrs, $processNames, $printed): Collection {
            $approvals = [];
            foreach ($chunk as $part) {
                $tdr = $tdrs->get($part->component->id);
                if (!$tdr?->usesStandaloneEc()) {
                    continue;
                }

                $anchor = 'first';
                $rightColumn = false;
                $quarantine = $part->hasQuarantine
                    ? $tdr->tdrProcesses->last(fn ($process) => $process->processName->hasIdentity('Quarantine'))
                    : null;
                $occurrences = [];
                foreach ($tdr->tdrProcesses as $process) {
                    $name = $process->processName;
                    if (ProcessName::isExactEcName($name->identityName())) {
                        if (!$process->ignore_row) {
                            $slot = $part->hasQuarantine ? ($rightColumn ? 'right' : 'left') : 'single';
                            $approvals[$anchor][$tdr->id.':'.$slot][] = $process;
                        }
                        continue;
                    }

                    $rightColumn = $rightColumn || $process === $quarantine;
                    if ($printed->has($name->id)) {
                        $index = $occurrences[$name->id] ?? 0;
                        $anchor = $name->id.':'.min($index, $printed->get($name->id)->count() - 1);
                        $occurrences[$name->id] = $index + 1;
                    }
                }
            }
            if ($approvals === []) {
                return $processNames;
            }

            $rows = collect($this->rows($approvals['first'] ?? []));
            $filled = $processNames->filter(fn ($name) => $name->id || $name->name !== '');
            foreach ($filled as $name) {
                $rows->push($name);
                $key = $name->id.':'.($name->sp_occurrence_index ?? 0);
                $rows->push(...$this->rows($approvals[$key] ?? []));
            }

            $blank = $processNames->filter(fn ($name) => !$name->id && $name->name === '');
            return $rows->concat($blank->take(max(0, 10 - $rows->count())));
        });
    }

    private function rows(array $approvalsBySlot): array
    {
        $rows = [];
        foreach ($approvalsBySlot as $slot => $approvals) {
            foreach ($approvals as $index => $approval) {
                $rows[$index] ??= (object) ['id' => $approval->process_names_id, 'standaloneEcCells' => []];
                $rows[$index]->standaloneEcCells[$slot] = $approval->id;
            }
        }

        return $rows;
    }
}
