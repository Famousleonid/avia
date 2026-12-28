<?php

namespace App\Services;

use App\Models\{EcRegisterEntry, EcRegisterRevision, Tdr, User, Workorder};
use App\Notifications\NewMessageNotification;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class EcScrap
{
    public static function denial(EcRegisterEntry $entry, ?EcRegisterRevision $revision): ?string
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

    private static function work(Tdr $part, \App\Models\TdrProcess $step): array
    {
        $steps = $part->tdrProcesses()->with('processName')->orderBy('sort_order')->get();
        $machining = $steps->firstWhere('id', $step->ec_source_machining_id);
        $operations = [];
        if ($machining && ($ids = TdrScrapDetails::machiningSpecs($machining))) {
            $visible = $machining->date_start || $machining->date_finish ? $ids : array_intersect($ids, $step->ecRepairIds());
            $names = \App\Models\Process::whereKey($visible)->pluck('process', 'id');
            foreach ($visible as $id) {
                $operations[$machining->id][$id] = ['name' => $names[$id] ?? 'Operation #'.$id, 'finished' => (bool) $machining->date_finish];
            }
        }
        $travelers = [];
        foreach (TdrScrapDetails::travelerGroups($steps) as $group => $members) {
            foreach ($members as $member) {
                $travelers[$group][$member->id] = ['name' => TdrScrapDetails::processLabel($member, $part)];
            }
        }
        return ['performed' => $operations, 'traveler_performed' => $travelers];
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
        $source = EcRepairHold::source($reason);
        $hold = EcRepairHold::forPart($part->id);
        if ($hold && ($hold['entry'] !== $entry->id || $hold['revision'] !== $revision?->id)) {
            return null;
        }
        $assemblies = TdrScrap::assemblies($part);
        $details = [
            'url' => route('ec.register.scrap', $entry), 'revision_id' => $revision?->id,
            'reference' => 'WO '.$wo->number.' · Sec '.$entry->form_line.' · '.($revision ? 'Rev. '.$revision->number : 'Original'),
            'part' => $part->component->name.' · P/N '.$pn.' · S/N '.($part->serial_number ?: '—').' · Qty '.$part->qty,
            'reason' => $reason, 'source' => $source, 'allowOrder' => !$part->component->np || $assemblies !== [],
            'assemblies' => $assemblies,
            'work' => self::work($part, $step),
            'technician' => $wo->user?->name,
        ];
        // Bind the confirmation to the exact saved decision and physical TDR, including identical P/Ns.
        $details['token'] = hash('sha256', json_encode([$details, $entry->version, $revision?->version,
            $step->id, $part->id, $part->component_id, $wo->id, $wo->user_id], JSON_THROW_ON_ERROR));

        return $details;
    }

    public static function canVerify(Workorder $wo, User $user): bool
    {
        return !$wo->done_at && !$wo->is_draft
            && ($user->roleIs(['Admin', 'Manager', 'Team Leader']) || (int) $wo->user_id === $user->id);
    }

    public static function verification(object $scrap): ?\App\Models\EcRegisterEvent
    {
        return EcRegisterEntry::find($scrap->ec_register_entry_id)?->events()
            ->where('action', 'Parts List verified')->where('details->scrap_id', $scrap->id)
            ->where('details->replacement_id', $scrap->replacement_id)->first();
    }

    public static function verifyPartsList(Tdr $part, User $actor, int $scrapId, int $replacement): void
    {
        DB::transaction(function () use ($part, $actor, $scrapId, $replacement) {
            $wo = Workorder::lockForUpdate()->findOrFail($part->workorder_id);
            abort_unless(self::canVerify($wo, $actor), 403);
            $part = $wo->tdrs()->lockForUpdate()->findOrFail($part->id);
            $scrap = DB::table('tdr_scraps')->where('tdr_id', $part->id)->where('id', $scrapId)
                ->where('replacement_id', $replacement)->whereNull('undone_at')->lockForUpdate()->first();
            abort_unless($part->isScrapped() && $scrap?->ec_register_entry_id && (int) $part->replaced_by_tdr_id === $replacement
                && app(WorkorderPartsList::class)->rows($wo)->contains('tdr_id', $replacement), 409,
                'The replacement changed or is missing from Parts List. Refresh the work order.');
            $entry = EcRegisterEntry::where('workorder_id', $wo->id)->lockForUpdate()->findOrFail($scrap->ec_register_entry_id);
            if (!self::verification($scrap)) {
                $entry->recordEvent('Parts List verified', [
                    'revision_id' => $scrap->ec_register_revision_id, 'scrap_id' => $scrapId,
                    'tdr_id' => $part->id, 'replacement_id' => $replacement,
                ], $actor);
            }
        }, 3);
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

            foreach ($prompt['work'] as $field => $groups) {
                $submitted = $data[$field] ?? [];
                if (count($submitted) !== count($groups)) {
                    throw ValidationException::withMessages([$field => 'Review the performed work in Scrap Part.']);
                }
                foreach ($groups as $key => $members) {
                    $values = $submitted[$key] ?? [];
                    if (count($members) !== count($values) || array_diff_key($members, $values)) {
                        throw ValidationException::withMessages([$field => 'Check the operations on this part.']);
                    }
                    if ($field === 'performed') {
                        $row = $part->tdrProcesses()->lockForUpdate()->findOrFail($key);
                        $data[$field][$key] += array_fill_keys(TdrScrapDetails::machiningSpecs($row), false);
                    }
                }
            }
            $link = ['ec_register_entry_id' => $id, 'ec_register_revision_id' => $revision?->id,
                'decision_source' => $prompt['source']];
            $part = app(TdrScrap::class)->record($part, $actor, [
                'process_id' => $step->id, 'scrapped_on' => $data['scrapped_on'],
                'assembly_id' => $data['assembly_id'] ?? null,
                'expected_order_id' => $data['expected_order_id'] ?? null,
                'confirm_archived_order' => $data['confirm_archived_order'] ?? null,
                'scrap_reason' => $data['scrap_reason'], 'decision' => $data['decision'],
                'description' => $data['description'] ?? null, 'performed' => $data['performed'] ?? [],
                'traveler_performed' => $data['traveler_performed'] ?? [],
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
            $message = $prompt['reference'].' · '.$prompt['part'].' · '.$prompt['reason'].'. Scrap this part. '.match (true) {
                $reused => 'ASSY '.$assembly.' linked to existing order #'.$replacement.'. No additional order needed.',
                (bool) $replacement => ($assembly ? 'ASSY '.$assembly : 'Replacement').' added to Parts List. Please arrange the replacement.',
                default => 'No replacement requested.',
            };
            if ($replacement) $message .= ' Verify the Parts List and print or update the existing copy.';
            $wo->user?->notifyNow(new NewMessageNotification(
                fromUserId: $actor->id, fromName: $actor->name, text: $message,
                url: route('tdrs.show', $wo).'#tdr-'.$part->id, type: 'workorder', event: 'ec_part_scrapped',
                severity: 'warning', title: 'WO '.$wo->number.' · Part scrapped',
                payload: ['workorder_id' => $wo->id, 'tdr_id' => $part->id, 'replacement_id' => $replacement,
                    'entry_id' => $entry->id, 'revision_id' => $revision?->id, 'order_reused' => $reused],
            ), ['database']);

            return ['replacement_id' => $replacement, 'order_reused' => $reused, 'notified' => (bool) $wo->user,
                'entries' => EcRegisterEntry::whereIn('tdr_process_id', $part->tdrProcesses()->pluck('id'))->pluck('id')];
        }, 3);
    }
}
