<?php

namespace App\Observers;

use App\Models\TdrProcess;
use App\Services\EcMachiningRegister;

class TdrProcessObserver
{
    public function created(TdrProcess $process): void
    {
        app(EcMachiningRegister::class)->processChange($process, null, null, $process->process_names_id, $process->tdrs_id);
    }

    public function updated(TdrProcess $process): void
    {
        if (!$process->wasChanged(['process_names_id', 'tdrs_id'])) {
            return;
        }

        app(EcMachiningRegister::class)->processChange(
            $process, $process->getRawOriginal('process_names_id'), $process->getRawOriginal('tdrs_id'),
            $process->process_names_id, $process->tdrs_id
        );
    }

    public function deleted(TdrProcess $process): void
    {
        app(EcMachiningRegister::class)->processChange($process, $process->process_names_id, $process->tdrs_id, null, null);
    }
}
