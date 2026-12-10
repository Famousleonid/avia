<?php

namespace App\Services\Workorders;

use App\Models\Code;
use App\Models\Workorder;

class DispositionReportSource
{
    public function forWorkorder(Workorder $workorder): array
    {
        $workorder->loadMissing('unit.manual.builder');
        $manual = $workorder->unit?->manual;
        $missingId = Code::missing()?->id;
        $tdrs = $workorder->tdrs()->inDisplayOrder()->with([
            'component', 'orderComponent' => fn ($query) => $query->withTrashed(),
            'orderComponentAssembly', 'codes', 'conditions', 'necessaries',
        ])->get();

        $missing = [];
        $findings = ['disassembly' => [], 'fits' => []];
        foreach ($tdrs as $tdr) {
            $component = $tdr->orderComponent ?? $tdr->component;
            $partNumber = trim((string) ($tdr->orderComponentAssembly?->assy_part_number ?: $component?->part_number));
            $name = trim((string) $component?->name, " \t\n\r\0\x0B,.");
            if ($name === '' && $partNumber === '') {
                continue;
            }

            if ($missingId !== null && (int) $tdr->codes_id === (int) $missingId) {
                $key = $partNumber !== '' ? strtoupper($partNumber) : 'row-'.$tdr->id;
                $part = $missing[$key] ?? ['name' => '', 'number' => $partNumber, 'qty' => 0];
                if (mb_strlen($name) > mb_strlen($part['name'])) {
                    $part['name'] = $name;
                }
                $part['qty'] += max(0, (int) $tdr->qty);
                $missing[$key] = $part;
                continue;
            }

            if ($tdr->use_tdr === false) {
                continue;
            }
            $classifications = array_map(fn ($value) => mb_strtolower(trim((string) $value)),
                [$tdr->conditions?->name, $tdr->codes?->name]);
            if (in_array('worn', $classifications, true)) {
                $section = 'fits';
            } elseif (array_intersect($classifications, ['corroded', 'damage', 'damaged'])) {
                $section = 'disassembly';
            } else {
                continue;
            }
            $description = trim((string) $tdr->description);
            $details = collect([$tdr->conditions?->name, $tdr->codes?->name,
                strcasecmp($description, $name) === 0 ? '' : $description,
                $tdr->isScrapped() ? 'Scrap' : $tdr->necessaries?->name])
                ->map(fn ($detail) => trim((string) $detail, " \t\n\r\0\x0B."))
                ->filter(fn ($detail) => $detail !== '')->unique(fn ($detail) => mb_strtolower($detail));
            $findings[$section][] = $this->partLabel($name, $partNumber, (int) $tdr->qty).'. '.$details->implode('. ').'.';
        }

        return [
            'manufacturer' => trim((string) $manual?->builder?->name),
            'manual' => trim((string) $manual?->number),
            'missing' => array_values(array_map(fn ($part) => $this->partLabel($part['name'], $part['number'], $part['qty']).'.', $missing)),
            ...$findings,
        ];
    }

    private function partLabel(string $name, string $partNumber, int $quantity): string
    {
        $label = $name;
        if ($quantity > 1) {
            $label .= ' (qty '.$quantity.')';
        }
        if ($partNumber !== '') {
            $label .= ($label !== '' ? ', ' : '').'P/N '.$partNumber;
        }

        return trim($label);
    }
}
