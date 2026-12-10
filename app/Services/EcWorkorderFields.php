<?php

namespace App\Services;

use App\Models\Tdr;
use App\Models\Workorder;

final class EcWorkorderFields
{
    public static function forWorkorder(Workorder $order, ?Tdr $tdr): array
    {
        $order->loadMissing('unit.manual.planes', 'unit.manual.plane');
        $unit = $order->unit;
        $manual = $unit?->manual;
        $aircraft = $manual?->planes->pluck('type')->filter()->unique()->values();
        $applicability = $aircraft?->count() === 1 ? $aircraft->first() : null;
        if ($aircraft?->isEmpty()) {
            $applicability = $manual?->plane?->type;
        }
        $part = $tdr?->component ?? $tdr?->orderComponent;

        return [
            'description' => $part?->name ?: $unit?->name,
            'assembly_part_number' => $unit?->part_number,
            'affected_part_number' => $part?->part_number,
            'applicability' => $applicability,
        ];
    }
}
