<?php

namespace App\Observers;

use App\Models\EcRegisterEntry;
use App\Models\Tdr;
use App\Models\Workorder;
use App\Services\EcMachiningRegister;
use App\Services\WorkorderStdProcessItemsService;

class TdrObserver
{
    public function deleting(Tdr $tdr): void
    {
        $tdr->assertActiveRoute();
    }

    public function updating(Tdr $tdr): void
    {
        if ($tdr->isDirty(['component_id', 'workorder_id', 'serial_number', 'tdr_type', 'necessaries_id', 'codes_id', 'qty'])) {
            $tdr->assertActiveRoute();
        }
    }

    public function saved(Tdr $tdr): void
    {
        $this->rebuildStdItems($tdr);
    }

    public function deleted(Tdr $tdr): void
    {
        $this->rebuildStdItems($tdr);
        if ($tdr->workorder_id && EcRegisterEntry::query()->visible()->managedByMachining()
            ->where('workorder_id', $tdr->workorder_id)->exists()) {
            app(EcMachiningRegister::class)->afterCommit($tdr, $tdr->workorder_id, false, auth()->user());
        }
    }

    public function restored(Tdr $tdr): void
    {
        $this->rebuildStdItems($tdr);
    }

    protected function rebuildStdItems(Tdr $tdr): void
    {
        if (! $tdr->workorder_id) {
            return;
        }

        $workorder = Workorder::query()->with('unit.manuals')->find($tdr->workorder_id);
        if (! $workorder) {
            return;
        }

        app(WorkorderStdProcessItemsService::class)->rebuild($workorder);
    }
}
