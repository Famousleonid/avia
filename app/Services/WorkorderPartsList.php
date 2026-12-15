<?php

namespace App\Services;

use App\Http\Controllers\Admin\TdrPrintFormController;
use App\Models\{Component, Tdr, Workorder, Necessary, Transfer};
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class WorkorderPartsList
{
    /** Mandatory replacements from the active KIT, excluding Extra Parts and crossed options. */
    public function kitReplacementQuantities(Workorder $workorder, ?Collection $kitRows = null): array
    {
        $quantities = [];
        foreach ($kitRows ?? app(TdrPrintFormController::class)->kitRows($workorder) as $row) {
            if (! empty($row['prl_crossed_out'])) {
                continue;
            }
            foreach ($row['kit_component_options'] ?? $row['prl_part_numbers'] ?? [] as $option) {
                if (! empty($option['crossed_out'])) {
                    continue;
                }
                $id = (int) $option['component_id'];
                $qty = max(0, (int) ($option['qty'] ?? $row['qty'] ?? 0));
                $quantities[$id] = max($quantities[$id] ?? 0, $qty);
            }
        }

        return $quantities;
    }

    public function rows(Workorder $workorder): Collection
    {
        $generator = app(TdrPrintFormController::class);
        [$kit, $prl] = $generator->receiptRows($workorder);
        $receipts = DB::table('workorder_part_receipts')->where('workorder_id', $workorder->id)->get()->keyBy('row_key');
        // Only inherit an unambiguous historical receipt from a TDR removed by KIT supply.
        $legacy = Tdr::where('workorder_id', $workorder->id)
            ->where('necessaries_id', Necessary::where('name', 'Order New')->value('id'))
            ->whereNotIn('id', $prl->filter(fn ($row) => $row instanceof Tdr)->pluck('id'))
            ->get();
        $transfers = Transfer::where('workorder_id', $workorder->id)->get();
        $usedLegacy = [];
        $paintReview = $workorder->usesStdReview();
        return $this->orderEntries($kit, $prl)
            ->map(function ($entry) use ($receipts, $legacy, $transfers, $paintReview, &$usedLegacy) {
                $row = $entry['row'];
                $part = $entry['part'];
                $key = $this->key($row);
                $activeIds = $part->options->reject(fn ($o) => !empty($o['crossed_out']))->pluck('component_id');
                if ($part->options->isEmpty()) $activeIds = collect([$part->component->id]);
                $tdr = $row instanceof Tdr ? $row : null;
                if (!$tdr && $part->component->kit) {
                    $matches = $legacy->filter(fn ($t) => !isset($usedLegacy[$t->id]) && (int) $t->qty === (int) data_get($row, 'qty') && $activeIds->contains($t->order_component_id ?: $t->component_id));
                    if ($matches->count() === 1) {
                        $tdr = $matches->first();
                        $usedLegacy[$tdr->id] = true;
                    }
                }
                $saved = $receipts->get($key);
                $paintCandidate = $paintReview && ! $part->crossed_out && $activeIds->unique()->count() === 1
                    ? (int) $activeIds->first() : null;
                if ($paintCandidate && ($assembly = $tdr?->orderComponentAssembly) && $assembly->assy_part_number) {
                    $source = $tdr->orderComponent ?? $tdr->component;
                    if ($assembly->assy_part_number !== $source?->part_number) {
                        $matches = Component::where('manual_id', $source?->manual_id)->where('part_number', $assembly->assy_part_number)
                            ->when($assembly->assy_ipl_num, fn ($query, $ipl) => $query->where('ipl_num', $ipl))->limit(2)->pluck('id');
                        $paintCandidate = $matches->count() === 1 ? (int) $matches->first() : null;
                    }
                }
                $paintQty = $paintCandidate && (int) ($saved->paint_component_id ?? 0) === $paintCandidate
                    && trim((string) ($saved->paint_process ?? '')) !== ''
                    ? min((int) $saved->paint_required_qty, (int) $saved->received_qty, (int) $part->qty) : 0;
                $transfer = $transfers->first(fn ($t) => $t->receipt_row_key === $key || ($tdr && (int) $t->tdr_id === (int) $tdr->id));
                return (object) ((array) $part + [
                    'id' => $key, 'transfer_id' => $transfer?->id, 'tdr_id' => $tdr?->id,
                    'orderComponent' => null,
                    'received_qty' => $saved?->received_qty,
                    'paint_candidate_id' => $paintCandidate,
                    'paint_required_qty' => $paintQty,
                    'paint_component_id' => $paintQty ? $paintCandidate : null,
                    'paint_process' => $paintQty ? $saved->paint_process : null,
                    'po_num' => $row instanceof Tdr ? $row->po_num : ($saved ? $saved->po_num : ($tdr?->po_num ?? data_get($row, 'po_num'))),
                    'received' => $row instanceof Tdr ? $row->received : ($saved ? $saved->received : $tdr?->received),
                ]);
            })->values();
    }

    public function requirements(Workorder $workorder): Collection
    {
        [$kit, $prl] = app(TdrPrintFormController::class)->receiptRows($workorder);
        return $this->orderEntries($kit, $prl)->pluck('part');
    }

    private function orderEntries(Collection $kit, Collection $prl): Collection
    {
        return $kit->map(fn ($row) => ['row' => $row, 'kit' => true])
            ->concat($prl->map(fn ($row) => ['row' => $row, 'kit' => false]))
            ->map(function (array $entry): array {
                ['row' => $row, 'kit' => $isKit] = $entry;
                $component = data_get($row, 'orderComponent') ?? data_get($row, 'component');
                $assembly = data_get($row, 'orderComponentAssembly');

                return ['row' => $row, 'part' => (object) [
                    'component' => (object) [
                        'id' => data_get($component, 'id'),
                        'ipl_num' => data_get($assembly, 'assy_ipl_num') ?: data_get($component, 'ipl_num'),
                        'part_number' => data_get($assembly, 'assy_part_number') ?: data_get($component, 'part_number'),
                        'name' => data_get($component, 'name'),
                        'kit' => $isKit,
                    ],
                    'qty' => data_get($row, 'qty'),
                    'options' => collect(data_get($row, 'prl_part_numbers', data_get($row, 'kit_component_options', []))),
                    'crossed_out' => (bool) data_get($row, 'prl_crossed_out', false),
                ]];
            })->values();
    }

    public function key($row): string
    {
        if ($row instanceof Tdr) return 'tdr:'.$row->id;
        if (empty($row['receipt_key'])) throw new \LogicException('Generated PRL row has no receipt identity.');
        $options = collect($row['prl_part_numbers'] ?? $row['kit_component_options'] ?? [])
            ->reject(fn ($o) => !empty($o['crossed_out']))
            ->map(fn ($o) => [(int) $o['component_id'], $o['qty'] ?? null])->sortBy(0)->values()->all();
        // A changed quantity or active variant is a new receipt, not an already received part.
        return $row['receipt_key'].':'.substr(hash('sha256', json_encode([(int) ($row['qty'] ?? 0), $options])), 0, 16);
    }

    public function forPrint(Workorder $workorder, Collection $rows): Collection
    {
        $displayRows = $this->rows($workorder)->keyBy('id');
        return $rows->map(function ($row) use ($displayRows) {
            $receipt = $displayRows->get($this->key($row));
            if ($receipt) {
                if ($row instanceof Tdr) $row->po_num = $receipt->po_num;
                else $row['po_num'] = $receipt->po_num;
            }
            return $row;
        });
    }
}
