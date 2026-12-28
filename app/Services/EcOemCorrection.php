<?php

namespace App\Services;

use App\Models\{EcRegisterEntry, EcRegisterRevision, User, Workorder};
use App\Notifications\NewMessageNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class EcOemCorrection
{
    public const EVENT = 'OEM decision corrected';

    public static function permitted(User $actor): bool
    {
        return $actor->roleIs(['Manager', 'Admin']) && $actor->can('ec.access');
    }

    public static function guardEvidence(EcRegisterEntry $entry, int $id): void
    {
        if ($entry->events()->where('action', self::EVENT)->where('details->media_id', $id)->exists()) {
            throw ValidationException::withMessages(['document' => 'This PDF supports an OEM correction and must be retained.']);
        }
    }

    public static function guardHistory(EcRegisterEntry $entry, ?int $revisionId = null): void
    {
        if ($entry->events()->where('action', self::EVENT)
            ->when($revisionId, fn ($query) => $query->where('details->revision_id', $revisionId))->exists()) {
            throw ValidationException::withMessages(['entry' => 'This record contains OEM correction history and must be retained.']);
        }
    }

    public static function available(EcRegisterEntry $entry, ?EcRegisterRevision $revision): bool
    {
        if ($entry->type !== 'CONC' || EcRepairHold::source(EcScrap::denial($entry, $revision) ?? '') !== 'oem') return false;
        $wo = $entry->workorder;
        $step = $entry->tdrProcess;
        $part = $step?->tdr;
        $number = EcWorkbookComparison::workorderNumber($entry->workorder_number);
        $serial = EcRegisterEntry::knownSerial($entry->affected_serial_number);

        return $wo && !$wo->done_at && !$wo->is_draft && !$entry->orderNewEvent
            && (!$number || $number === EcWorkbookComparison::workorderNumber((string) $wo->number))
            && $part && !$part->isScrapped() && $part->workorder_id === $wo->id && !$step->ignore_row
            && ($step->processName?->hasIdentity('EC') || $step->processName?->hasIdentity('Machining (EC)'))
            && filled($part->component?->part_number)
            && (blank($entry->affected_part_number) || strcasecmp(trim($entry->affected_part_number), trim($part->component->part_number)) === 0)
            && (!$serial || strcasecmp($serial, trim((string) $part->serial_number)) === 0);
    }

    public function process(int $id, User $actor, array $data): array
    {
        abort_unless(self::permitted($actor), 403);
        $snapshot = EcRegisterEntry::visible()->with('tdrProcess')->findOrFail($id);
        $partId = $snapshot->tdrProcess?->tdrs_id;
        abort_unless($partId && $snapshot->workorder_id, 409, 'Check the WO and EC process link before correcting this decision.');

        return DB::transaction(function () use ($snapshot, $partId, $actor, $data) {
            // Match the scrap lock order. Rebuild both the review and the intended result under lock.
            $wo = Workorder::lockForUpdate()->findOrFail($snapshot->workorder_id);
            $part = $wo->tdrs()->lockForUpdate()->findOrFail($partId);
            $step = $part->tdrProcesses()->lockForUpdate()->findOrFail($snapshot->tdr_process_id);
            $entry = EcRegisterEntry::visible()->where('workorder_id', $wo->id)->where('tdr_process_id', $step->id)
                ->lockForUpdate()->findOrFail($snapshot->id);
            $entry->setRelation('workorder', $wo)->setRelation('tdrProcess', $step->setRelation('tdr', $part));
            $revision = empty($data['revision_id']) ? null : $entry->revisions()->lockForUpdate()->findOrFail($data['revision_id']);
            $record = $revision ?? $entry;
            abort_unless((int) $data['entry_version'] === (int) $entry->version
                && (int) $data['version'] === (int) $record->version && self::available($entry, $revision)
                && !DB::table('tdr_scraps')->where('tdr_id', $partId)->whereNull('undone_at')->exists(),
                409, 'This decision is no longer available for correction. Reopen the EC card.');

            $documents = $revision
                ? $entry->revisionDocuments()->where('custom_properties->ec_register_revision_id', $revision->id)
                : $entry->documents()->whereNull('custom_properties->ec_register_revision_id');
            $pdf = $documents->where('mime_type', 'application/pdf')->lockForUpdate()->find($data['media_id']);
            abort_unless($pdf, 422, 'Select a supporting PDF attached to this exact EC and revision.');
            $library = app(EcDocumentLibrary::class);
            $hash = $library->fingerprint($library->filePath($pdf));
            abort_if($pdf->getCustomProperty('sha256') && $hash !== $pdf->getCustomProperty('sha256'),
                409, 'The supporting PDF changed. Verify the document before continuing.');

            $other = EcRepairHold::forParts([$partId], $entry->id, $revision?->id)->get($partId);
            $customer = $data['result'] === 'customer';
            $reference = 'WO '.$wo->number.' · Sec '.$entry->form_line.' · '.($revision ? 'Rev. '.$revision->number : 'Original');
            $identity = 'P/N '.$part->component->part_number.' · S/N '.($part->serial_number ?: '—');
            $fields = ['approval_number', 'approval_choice', 'sent_on', 'issue_date', 'received_on'];
            if (!$revision) $fields[] = 'status';
            $before = $record->only($fields);
            // Only a literal historic denial is cleared. Preserve actual EC numbers and all correspondence.
            if (EcRegisterEntry::legacyApprovalAction($record->approval_number) === 'rejected') $record->approval_number = null;
            $record->approval_choice = $customer ? ['label' => 'Declined by customer', 'action' => 'rejected'] : null;
            if (!$revision) $record->status = $customer ? 'rejected' : ($entry->sent_on ? 'sent' : 'draft');
            $after = $record->only($fields);
            $result = $customer ? 'Declined by customer' : ($revision ? 'Revision decision cleared' : EcRegisterEntry::STATUSES[$entry->status]);
            $remaining = $other['label'] ?? ($customer ? 'REPAIR ON HOLD' : null);
            $review = [
                'reference' => $reference, 'part' => $identity,
                'document' => EcRegisterEntry::worksheetDocumentLink($pdf)['displayName'],
                'reason' => trim($data['reason']), 'result' => $result,
                'effect' => $remaining ? $remaining.' · Stop work.'.($other ? ' Other decision: '.$other['reference'].'.' : '')
                    : 'The EC stop on this part will be lifted. This does not approve a repair.',
            ];
            $audit = [
                'revision_id' => $revision?->id, 'workorder_id' => $wo->id, 'tdr_id' => $partId, 'tdr_process_id' => $step->id,
                'entry_version' => $entry->version, 'version' => $record->version,
                'before' => $before, 'after' => $after, 'other_hold' => $other, 'technician_id' => $wo->user_id,
                'media_id' => $pdf->id, 'sha256' => $hash, 'review' => $review,
            ];
            $token = hash_hmac('sha256', json_encode([$actor->id, $entry->id, $audit], JSON_THROW_ON_ERROR), config('app.key'));
            if ($data['stage'] === 'review') {
                return $review + [
                    'token' => $token,
                    'other_url' => $other ? route('ec.register.edit', [
                        'entry' => $other['entry'], 'revision' => $other['revision'],
                    ]) : null,
                ];
            }

            abort_unless(hash_equals($token, $data['token']), 409, 'The reviewed information changed. Review the correction again.');
            $record->version++;
            $record->save();
            $hold = EcRepairHold::forPart($partId);
            abort_unless(($hold['label'] ?? null) === $remaining, 409, 'The repair hold changed. Review the correction again.');
            $entry->recordEvent(self::EVENT, $audit + ['confirmed' => true, 'remaining_hold' => $hold], $actor);
            $message = $hold ? $hold['label'].' · Stop work. Review '.$hold['reference'].'.'
                : 'The EC stop was lifted. This is not a repair approval. Review Form 120.';
            $wo->user?->notifyNow(new NewMessageNotification(
                fromUserId: $actor->id, fromName: $actor->name,
                text: $reference.' · '.$identity.'. OEM refusal corrected. '.$result.'. '.$message,
                url: route('tdrs.show', $wo).'#tdr-'.$partId, type: 'workorder', event: 'ec_oem_corrected',
                severity: 'warning', title: 'WO '.$wo->number.' · OEM decision corrected',
                payload: ['workorder_id' => $wo->id, 'tdr_id' => $partId, 'entry_id' => $entry->id, 'revision_id' => $revision?->id],
            ), ['database']);

            return ['message' => 'OEM decision corrected. '.$message];
        }, 3);
    }
}
