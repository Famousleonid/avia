<?php

namespace App\Services;

use App\Models\{EcRegisterEntry, EcRegisterRevision, TdrProcess, User};
use App\Notifications\NewMessageNotification;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/** Derive the stop from the exact EC link. Undoing a disposition cannot release the decision. */
final class EcRepairHold
{
    public static function source(string $label): string
    {
        $label = strtolower(trim($label));
        return match (true) {
            str_contains($label, 'customer') => 'customer',
            str_contains($label, 'oem') => 'oem',
            default => 'ec',
        };
    }

    public static function forPart(int $tdrId): ?array
    {
        return self::forParts([$tdrId])->get($tdrId);
    }

    public static function forParts(array $ids, ?int $excludeEntry = null, ?int $excludeRevision = null): Collection
    {
        $holds = collect();
        if (!$ids) return $holds;
        $steps = TdrProcess::whereIn('tdrs_id', $ids)->select('id');
        $entries = EcRegisterEntry::where('type', 'CONC')->forActiveRoutes()
            ->whereIn('tdr_process_id', $steps)
            ->with(['revisions', 'tdrProcess:id,tdrs_id'])->orderByDesc('id')->get();
        foreach ($entries as $entry) {
            $id = $entry->tdrProcess?->tdrs_id;
            if (!$id) continue;
            foreach ([...$entry->revisions->sortByDesc('number'), null] as $revision) {
                // Preview a correction without writing the proposed change, even temporarily.
                if ($entry->id === $excludeEntry && $revision?->id === $excludeRevision) continue;
                $reason = EcScrap::denial($entry, $revision);
                if (!$reason) continue;
                $source = self::source($reason);
                // Never relabel an old, unattributed "Denied" as an OEM instruction.
                if ($source === 'ec' || (isset($holds[$id]) && ($holds[$id]['source'] === 'oem' || $source !== 'oem'))) continue;
                $holds[$id] = self::details($entry, $revision, $reason);
            }
        }

        return $holds;
    }

    private static function details(EcRegisterEntry $entry, ?EcRegisterRevision $revision, string $reason): array
    {
        $source = self::source($reason);
        return [
            'entry' => $entry->id, 'revision' => $revision?->id,
            'reference' => 'Sec '.$entry->form_line.' · '.($revision ? 'Rev. '.$revision->number : 'Original'),
            'label' => $source === 'oem' ? 'SCRAP REQUIRED' : 'REPAIR ON HOLD',
            'source' => $source, 'reason' => $reason,
        ];
    }

    public static function assertReleased(int $tdrId): void
    {
        if ($hold = self::forPart($tdrId)) {
            throw ValidationException::withMessages(['part' => $hold['label'].' · '.$hold['reference'].' · '.$hold['reason'].'. Review Form 120.']);
        }
    }

    public static function guardDecision(EcRegisterEntry $entry, ?EcRegisterRevision $revision = null): void
    {
        $record = $revision ?? $entry;
        if (!$entry->tdr_process_id || !$record->isDirty(['approval_number', 'approval_choice', 'status', 'type', 'affected_part_number'])) return;
        $part = $entry->tdrProcess?->tdr()->lockForUpdate()->first();
        if (!$part) return;
        $hold = self::forPart($part->id);
        if ($part->isScrapped() || ($hold && $hold['source'] === 'oem')) {
            throw ValidationException::withMessages(['approval_choice' => 'This decision is locked. The part cannot be released for repair.']);
        }
        if ($hold && $entry->isDirty(['type', 'affected_part_number'])) {
            throw ValidationException::withMessages(['part' => 'The identity of a part on hold cannot be changed.']);
        }
    }

    public static function notify(EcRegisterEntry $entry, ?EcRegisterRevision $revision, ?string $previous, User $actor): void
    {
        $reason = EcScrap::denial($entry, $revision);
        if (!$reason || $previous === $reason || $entry->type !== 'CONC' || !$entry->tdr_process_id) return;
        $part = $entry->tdrProcess?->tdr;
        if (!$part || $part->workorder_id !== $entry->workorder_id || $part->isScrapped()) return;
        $wo = $part->workorder;
        if (!$wo?->user || $wo->done_at || $wo->is_draft || $entry->orderNewEvent) return;
        $info = self::details($entry, $revision, $reason);
        if ($info['source'] === 'ec') return;
        $oem = $info['source'] === 'oem';
        $action = $oem ? 'Scrap required. Stop all work. Await Form 120 confirmation before processing the replacement.'
            : 'Stop work. Await the Form 120 disposition before processing a replacement.';
        $wo->user->notifyNow(new NewMessageNotification(
            fromUserId: $actor->id, fromName: $actor->name,
            text: 'WO '.$wo->number.' · '.$info['reference'].' · P/N '.$part->component?->part_number.' · S/N '.($part->serial_number ?: '—').'. '.$reason.'. '.$action,
            url: route('tdrs.show', $wo).'#tdr-'.$part->id, type: 'workorder', event: 'ec_repair_hold',
            severity: 'warning', title: 'WO '.$wo->number.' · '.$info['label'],
            payload: ['workorder_id' => $wo->id, 'tdr_id' => $part->id, 'entry_id' => $entry->id, 'revision_id' => $revision?->id],
        ), ['database']);
    }
}
