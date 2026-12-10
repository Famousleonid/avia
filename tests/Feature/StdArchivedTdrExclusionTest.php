<?php

namespace Tests\Feature;

use App\Models\Code;
use App\Models\Component;
use App\Models\Necessary;
use App\Models\Tdr;
use App\Services\WorkorderStdProcessItemsService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\BuildsDomainData;
use Tests\TestCase;

class StdArchivedTdrExclusionTest extends TestCase
{
    use BuildsDomainData, DatabaseTransactions;

    public function test_archived_tdr_does_not_subtract_or_supply_defect_labels_but_active_hidden_exclusions_remain(): void
    {
        $wo = $this->createWorkorder(['scope_type' => 'full_unit']);
        $manual = $wo->unit->manuals;
        $parts = [];
        $activeRows = [];
        $oldRows = [];
        foreach (['Repair', 'Missing', 'Order New'] as $index => $necessary) {
            $base = '1-'.(100 + $index * 10);
            $old = $this->createComponent($manual, ['ipl_num' => $base.'A',
                'part_number' => 'OLD-'.$index, 'ndt_list' => false, 'cad_list' => false]);
            $oldRows[] = Tdr::create(['workorder_id' => $wo->id, 'component_id' => $old->id,
                'qty' => 10, 'necessaries_id' => Necessary::firstOrCreate(['name' => $necessary])->id,
                'codes_id' => Code::firstOrCreate(['name' => 'Corroded'])->id,
                'use_tdr' => true, 'use_process_forms' => true]);
            $old->delete();
            $part = $this->createComponent($manual, ['ipl_num' => $base.'B', 'part_number' => 'CURRENT-'.$index,
                'units_assy' => 2, 'ndt_list' => true, 'cad_list' => true,
                'stress_relief_list' => true, 'paint_list' => true]);
            $parts[] = $part;
            $activeRows[] = Tdr::create(['workorder_id' => $wo->id, 'component_id' => $part->id,
                'qty' => 1, 'necessaries_id' => Necessary::firstOrCreate(['name' => $necessary])->id,
                'codes_id' => Code::firstOrCreate(['name' => 'Damage'])->id,
                'use_tdr' => false, 'use_process_forms' => false]);
        }
        $history = collect($oldRows)->map(fn ($row) => $row->fresh()->getAttributes())->all();
        $service = app(WorkorderStdProcessItemsService::class);
        $service->rebuild($wo);
        foreach (['ndt', 'cad', 'stress', 'paint'] as $type) {
            $rows = collect($service->snapshotRowsForWorkorder($wo, $type))->keyBy('component_id');
            foreach ($parts as $part) {
                $this->assertSame(1, $rows[$part->id]['qty'], $type.' must subtract only the active TDR');
            }
        }
        foreach ($activeRows as $row) $row->update(['qty' => 2]);
        $service->rebuild($wo);
        foreach (['ndt', 'cad', 'stress', 'paint'] as $type) {
            $this->assertSame([], $service->snapshotRowsForWorkorder($wo, $type));
            $preview = collect($service->snapshotRowsForWorkorder($wo, $type, true))->keyBy('component_id');
            foreach ($parts as $part) {
                $this->assertSame(0, $preview[$part->id]['qty']);
                $this->assertSame('Damage', $preview[$part->id]['group_crossout_reason']);
            }
        }
        // With only archived history left, all two units remain available for STD work.
        foreach ($activeRows as $row) $row->update(['qty' => 1, 'necessaries_id' => null, 'codes_id' => null]);
        $service->rebuild($wo);
        foreach (['ndt', 'cad', 'stress', 'paint'] as $type) {
            $rows = collect($service->snapshotRowsForWorkorder($wo, $type))->keyBy('component_id');
            foreach ($parts as $part) $this->assertSame(2, $rows[$part->id]['qty']);
        }
        $this->assertSame($history, collect($oldRows)->map(fn ($row) => $row->fresh()->getAttributes())->all());
        foreach ($oldRows as $row) $this->assertTrue($row->fresh()->component->trashed());
    }
}
