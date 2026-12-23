<?php

namespace App\Services;

use App\Models\{EcRegisterEntry, EcRegisterRevision, Tdr, User, Workorder};
use App\Notifications\NewMessageNotification;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class EcScrap
{
    private static function denial(EcRegisterEntry $entry, ?EcRegisterRevision $revision): ?string
    {
        $result = $revision ?? $entry;
        $choice = $result->approval_choice;
        if ($choice) {
            return $choice['action'] === 'rejected' ? $choice['label'] : null;
        }
        if (EcRegisterEntry::legacyApprovalAction($result->approval_number) === 'rejected') {
            return trim($result->approval_number);
        }

        return !$revision && $entry->status === 'rejected' ? 'Denied' : null;
    }

    public static function guardTdr(Tdr $part, Collection $steps): void
    {
        if ($steps->isEmpty()) {
            return;
        }
        $legacy = !$part->usesStandaloneEc() && $steps->contains(fn ($step) => $step->processName?->hasIdentity('Machining (EC)'));
        $cards = EcRegisterEntry::where('type', 'CONC')->where(function ($query) use ($steps, $part, $legacy) {
            $query->whereIn('tdr_process_id', $steps->modelKeys());
            if ($legacy) {
                $query->orWhere(fn ($shared) => $shared->where('workorder_id', $part->workorder_id)
                    ->whereNull('tdr_process_id')->managedByMachining()->forActiveRoutes());
            }
        })
            ->with('revisions')->lockForUpdate()->get();
        foreach ($cards as $card) {
            if (self::denial($card, null) || $card->revisions->contains(fn ($rev) => self::denial($card, $rev) !== null)) {
                throw ValidationException::withMessages(['part' => 'Please contact your manager or administrator.']);
            }
        }
    }

    public static function prompt(EcRegisterEntry $entry, ?EcRegisterRevision $revision = null): ?array
    {
        if ($entry->type !== 'CONC' || !($reason = self::denial($entry, $revision))) {
            return null;
        }
        $step = $entry->tdrProcess;
        $part = $step?->tdr;
        if ($part?->isScrapped() || $entry->workorder?->done_at || $entry->workorder?->is_draft
            || $entry->orderNewEvent) {
            return null;
        }
        $pn = $part?->component?->part_number;
        $serial = EcRegisterEntry::knownSerial($entry->affected_serial_number);
        if (!$part || !$pn || $part->workorder_id !== $entry->workorder_id
            || !($step->processName?->hasIdentity('EC') || $step->processName?->hasIdentity('Machining (EC)'))
            || (filled($entry->affected_part_number) && strcasecmp(trim($entry->affected_part_number), trim($pn)) !== 0)
            || ($serial && strcasecmp($serial, trim((string) $part->serial_number)) !== 0)) {
            return ['blocked' => 'Check the TDR link, Work Order, P/N and S/N in Check EC before scrapping this part.'];
        }
        $wo = $part->workorder;
        $source = match (true) {
            str_contains(strtolower($reason), 'customer') => 'customer',
            str_contains(strtolower($reason), 'oem') => 'oem',
            default => 'ec',
        };
        $assemblies = TdrScrap::assemblies($part);
        $details = [
            'url' => route('ec.register.scrap', $entry), 'revision_id' => $revision?->id,
            'reference' => 'WO '.$wo->number.' · Sec '.$entry->form_line.' · '.($revision ? 'Rev. '.$revision->number : 'Original'),
            'part' => $part->component->name.' · P/N '.$pn.' · S/N '.($part->serial_number ?: '—').' · Qty '.$part->qty,
            'reason' => $reason, 'source' => $source, 'allowOrder' => !$part->component->np || $assemblies !== [],
            'assemblies' => $assemblies,
            'technician' => $wo->user?->name,
        ];
        // Bind the confirmation to the exact saved decision and physical TDR, including identical P/Ns.
        $details['token'] = hash('sha256', json_encode([$details, $entry->version, $revision?->version,
            $step->id, $part->id, $part->component_id, $wo->id, $wo->user_id], JSON_THROW_ON_ERROR));

        return $details;
    }

    public function confirm(int $id, User $actor, array $data): array
    {
        abort_unless($actor->can('ec.access'), 403);

        return DB::transaction(function () use ($id, $actor, $data) {
            $snapshot = EcRegisterEntry::visible()->where('type', 'CONC')->findOrFail($id);
            $wo = Workorder::lockForUpdate()->findOrFail($snapshot->workorder_id);
            $part = $wo->tdrs()->lockForUpdate()->findOrFail($snapshot->tdrProcess?->tdrs_id);
            $step = $part->tdrProcesses()->lockForUpdate()->findOrFail($snapshot->tdr_process_id);
            $entry = EcRegisterEntry::visible()->where('tdr_process_id', $step->id)->lockForUpdate()->findOrFail($id);
            $entry->setRelation('tdrProcess', $step->setRelation('tdr', $part->setRelation('workorder', $wo)));
            $revision = empty($data['revision_id']) ? null : $entry->revisions()->lockForUpdate()->findOrFail($data['revision_id']);
            $prompt = self::prompt($entry, $revision);
            abort_unless(isset($prompt['token']) && hash_equals($prompt['token'], $data['token']), 409,
                'The decision or part changed. Reopen the EC card before confirming.');

            $link = ['ec_register_entry_id' => $id, 'ec_register_revision_id' => $revision?->id,
                'decision_source' => $prompt['source']];
            $part = app(TdrScrap::class)->record($part, $actor, [
                'process_id' => $step->id, 'scrapped_on' => $data['scrapped_on'],
                'assembly_id' => $data['assembly_id'] ?? null,
                'expected_order_id' => $data['expected_order_id'] ?? null,
                'confirm_archived_order' => $data['confirm_archived_order'] ?? null,
                'scrap_reason' => $data['scrap_reason'], 'decision' => $data['decision'],
            ], $link);
            $replacement = $part->replaced_by_tdr_id;
            $order = $part->replacedByTdr;
            $reused = $order && !$order->wasRecentlyCreated;
            $assembly = $order && $part->component->np
                ? ($order->orderComponentAssembly?->assy_part_number ?: $order->orderComponent?->part_number) : null;
            $entry->recordEvent('Part scrapped', [
                'revision_id' => $revision?->id, 'tdr_id' => $part->id, 'replacement_id' => $replacement,
                'assembly_part_number' => $assembly, 'order_reused' => $reused,
                'decision' => $prompt['reason'], 'reason' => $data['scrap_reason'], 'scrapped_on' => $data['scrapped_on'],
            ], $actor);
            $message = 'WO '.$wo->number.' · '.$prompt['part'].' scrapped. '.match (true) {
                $reused => 'ASSY '.$assembly.' linked to existing order #'.$replacement.'. No additional order needed.',
                (bool) $replacement => ($assembly ? 'ASSY '.$assembly : 'Replacement').' added to Parts List. Please arrange the replacement.',
                default => 'No replacement requested.',
            };
            $wo->user?->notifyNow(new NewMessageNotification(
                fromUserId: $actor->id, fromName: $actor->name, text: $message,
                url: route('tdrs.show', $wo).'#tdr-'.$part->id, type: 'workorder', event: 'ec_part_scrapped',
                severity: 'warning', title: 'WO '.$wo->number.' · Part scrapped',
                payload: ['workorder_id' => $wo->id, 'tdr_id' => $part->id, 'replacement_id' => $replacement],
            ), ['database']);

            return ['replacement_id' => $replacement, 'order_reused' => $reused, 'notified' => (bool) $wo->user,
                'entries' => EcRegisterEntry::whereIn('tdr_process_id', $part->tdrProcesses()->pluck('id'))->pluck('id')];
        }, 3);
    }
}
