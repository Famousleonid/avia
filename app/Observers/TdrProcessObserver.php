<?php

namespace App\Observers;

use App\Models\Tdr;
use App\Models\TdrProcess;
use App\Services\EcMachiningRegister;

class TdrProcessObserver
{
    public function saving(TdrProcess $process): void
    {
        // An outstanding external RO can still return after a disposition.
        $originalRo = trim((string) $process->getRawOriginal('repair_order'));
        if ($process->exists && $originalRo !== '' && strcasecmp($originalRo, 'AT') !== 0
            && !$process->getRawOriginal('date_finish') && $process->date_finish
            && !array_diff(array_keys($process->getDirty()), ['date_finish', 'date_finish_user_id', 'date_finish_user', 'user_id', 'updated_at'])) {
            return;
        }
        $this->guardHistory($process);
    }

    public function deleting(TdrProcess $process): void
    {
        $this->guardHistory($process);
        if (\App\Models\EcRegisterEntry::where('tdr_process_id', $process->id)->forActiveRoutes()->exists()) {
            throw \Illuminate\Validation\ValidationException::withMessages(['rows' => 'Please contact your manager or administrator.']);
        }
    }

    private function guardHistory(TdrProcess $process): void
    {
        $ids = array_filter([$process->tdrs_id, $process->getRawOriginal('tdrs_id')]);
        if ($ids) {
            Tdr::whereKey(array_unique($ids))->where('result_status', Tdr::RESULT_SCRAPPED)
                ->first(['id', 'result_status'])?->assertActiveRoute();
        }
    }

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
