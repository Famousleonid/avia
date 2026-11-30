<?php

namespace App\Services;

use App\Models\QuantumRoLine;
use Illuminate\Support\Facades\Crypt;

class QuantumRoSourcePresence
{
    public function checks(): array
    {
        return QuantumRoLine::query()
            ->whereIn('apply_status', ['unresolved', 'error'])
            ->where('rod_auto_key', '>', 0)
            ->orderBy('id')->get()
            ->map(fn (QuantumRoLine $line) => [
                'rod_auto_key' => $line->rod_auto_key,
                'token' => Crypt::encryptString(json_encode([
                    'id' => $line->id,
                    'rod_auto_key' => $line->rod_auto_key,
                    'hash' => $line->source_hash,
                    'run_id' => $line->last_sync_run_id,
                    'expires' => now()->addMinutes(15)->timestamp,
                ], JSON_THROW_ON_ERROR)),
            ])->all();
    }

    // Called inside the receiving transaction, after all incoming rows are staged.
    public function confirmDeleted(array $confirmations, int $runId): int
    {
        $count = 0;
        foreach ($confirmations as $confirmation) {
            try {
                $proof = json_decode(Crypt::decryptString($confirmation['token']), true, 512, JSON_THROW_ON_ERROR);
            } catch (\Throwable) {
                continue;
            }
            if (($proof['expires'] ?? 0) < now()->timestamp
                || (int) ($proof['rod_auto_key'] ?? 0) !== (int) $confirmation['rod_auto_key']) {
                continue;
            }
            $line = QuantumRoLine::query()->lockForUpdate()->find($proof['id'] ?? 0);
            if (! $line || ! in_array($line->apply_status, ['unresolved', 'error'], true)
                || (int) $line->rod_auto_key !== (int) $confirmation['rod_auto_key']
                || $line->source_hash !== ($proof['hash'] ?? null)
                || $line->last_sync_run_id !== ($proof['run_id'] ?? null)) {
                continue;
            }
            $previousStatus = $line->apply_status;
            $line->forceFill(['apply_status' => QuantumRoLine::SOURCE_DELETED])->save();
            activity('quantum_ro_line')->performedOn($line)->event('source_deleted')
                ->withProperties([
                    'source_uid' => $line->source_uid, 'ro_number' => $line->ro_number,
                    'wo_number' => $line->wo_number, 'confirmation_run_id' => $runId,
                    'previous_status' => $previousStatus, 'previous_message' => $line->apply_message,
                    'last_seen_at' => $line->last_seen_at?->toIso8601String(),
                    'applied_targets' => $line->applied_targets,
                ])->log('Quantum RO detail confirmed deleted; warning archived');
            $count++;
        }
        return $count;
    }

    public function restore(QuantumRoLine $line): void
    {
        if ($line->apply_status !== QuantumRoLine::SOURCE_DELETED) {
            return;
        }
        activity('quantum_ro_line')->performedOn($line)->event('source_reappeared')
            ->withProperties(['source_uid' => $line->source_uid, 'previous_message' => $line->apply_message])
            ->log('Quantum RO detail reappeared; queued for matching');
        // Retain target snapshots: normal remap protection must still run.
        $line->forceFill(['apply_status' => 'pending']);
    }
}
