<?php

namespace App\Services;

use App\Models\{EcRegisterEntry, EcRegisterRevision, User};
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class EcLegacyDecisions
{
    private const EVENT = 'Legacy decision reviewed';
    private const LABELS = [
        'oem' => 'Denied by OEM',
        'customer' => 'Declined by customer',
        'historical' => 'Historical record',
        'scrapped' => 'Already scrapped',
        'review' => 'Requires review',
    ];

    private function entries()
    {
        return EcRegisterEntry::query()->visible()->where('type', 'CONC')->with([
            'revisions', 'events' => fn ($q) => $q->where('action', self::EVENT)->latest('id'),
            'orderNewEvent', 'workorder.user:id,name', 'tdrProcess.processName', 'tdrProcess.tdr.component',
        ]);
    }

    public function rows(): Collection
    {
        $rows = collect();
        foreach ($this->entries()->orderBy('form_line')->get() as $entry) {
            foreach ([null, ...$entry->revisions->sortBy('number')] as $revision) {
                if ($row = $this->inspect($entry, $revision)) {
                    $rows->push($row);
                }
            }
        }

        return $rows->sortBy('priority')->values();
    }

    private function inspect(EcRegisterEntry $entry, ?EcRegisterRevision $revision): ?array
    {
        $record = $revision ?? $entry;
        $decision = EcScrap::denial($entry, $revision);
        $last = $entry->events->first(fn ($event) => ($event->details['revision_id'] ?? null) === $revision?->id);
        if (!$decision || (!$last && $record->approval_choice && EcRepairHold::source($decision) !== 'ec')) {
            return null;
        }

        $wo = $entry->workorder;
        $step = $entry->tdrProcess;
        $part = $step?->tdr;
        $pn = trim((string) $entry->affected_part_number);
        $sn = EcRegisterEntry::knownSerial($entry->affected_serial_number);
        $number = EcWorkbookComparison::workorderNumber($entry->workorder_number);
        $closed = $wo?->done_at || $entry->orderNewEvent;
        $problem = match (true) {
            !$wo => 'Work order not linked',
            $number && $number !== EcWorkbookComparison::workorderNumber((string) $wo->number) => 'WO number mismatch',
            $wo->is_draft => 'Draft work order',
            !$part => 'No linked EC process',
            $part->workorder_id !== $wo->id => 'Process belongs to another WO',
            $step->ignore_row || !($step->processName?->hasIdentity('EC') || $step->processName?->hasIdentity('Machining (EC)')) => 'Check the process type',
            !$pn || strcasecmp($pn, trim((string) $part->component?->part_number)) !== 0 => 'Check the affected P/N',
            !$sn || strcasecmp($sn, trim((string) $part->serial_number)) !== 0 => 'Check the affected S/N',
            default => null,
        };
        $scrapId = !$problem && $part->isScrapped() ? DB::table('tdr_scraps')->where('tdr_id', $part->id)
            ->whereNull('undone_at')->value('id') : null;
        $orders = [];
        $allowed = ['review'];
        $status = 'Requires review';
        $priority = 1;
        $message = $problem;
        if ($scrapId) {
            $allowed[] = 'scrapped';
            $message = 'Active scrap #'.$scrapId.'. Verify the existing record.';
        } elseif ($closed || !$wo) {
            $allowed[] = 'historical';
            $message = !$wo ? $problem : ($wo->done_at ? 'Closed WO' : 'Repair route closed');
            $priority = 2;
        } elseif (!$problem) {
            $hold = EcRepairHold::forPart($part->id);
            if ($hold) {
                $status = $hold['label'];
                $message = $hold['reference'].' · '.$hold['reason'];
                $priority = 2;
            } elseif (!TdrScrap::available($part)) {
                $message = 'Part unavailable for disposition';
            } elseif (EcRepairHold::source($decision) === 'ec') {
                $orders = TdrScrap::assemblies($part);
                $status = 'Source needed';
                $message = 'WO, EC process, P/N and S/N match.';
                $priority = 0;
                $allowed = ['oem', 'customer', 'review'];
            }
        }
        if ($last && in_array($last->details['result'] ?? null, ['historical', 'scrapped'], true)
            && in_array($last->details['result'], $allowed, true)
            && ($last->details['scrap_id'] ?? null) === $scrapId) {
            $status = self::LABELS[$last->details['result']];
            $allowed = [];
            $priority = 3;
        }
        $token = hash('sha256', json_encode([
            $entry->id, $entry->version, $revision?->id, $revision?->version, $decision,
            $wo?->id, $wo?->user_id, $step?->id, $part?->id, $pn, $sn, $scrapId,
            $last?->id, $status, $message, $allowed, $orders,
        ], JSON_THROW_ON_ERROR));

        return compact('entry', 'revision', 'decision', 'wo', 'part', 'pn', 'sn', 'orders', 'status',
            'message', 'priority', 'token', 'last', 'scrapId') + [
                'options' => array_intersect_key(self::LABELS, array_flip($allowed)),
                'original' => $entry->events->last(fn ($event) => ($event->details['revision_id'] ?? null) === $revision?->id)
                    ?->details['previous'] ?? $decision,
            ];
    }

    public function review(int $entryId, array $data, User $actor): void
    {
        abort_unless($actor->can('ec.access'), 403);
        $snapshot = EcRegisterEntry::visible()->with('tdrProcess')->findOrFail($entryId);
        DB::transaction(function () use ($entryId, $data, $actor, $snapshot) {
            // Use the same WO → part → process → EC lock order as Form 120 scrap.
            $snapshot->workorder()->lockForUpdate()->first();
            $snapshot->tdrProcess?->tdr()->lockForUpdate()->first();
            $snapshot->tdrProcess()->lockForUpdate()->first();
            $entry = $this->entries()->lockForUpdate()->findOrFail($entryId);
            if ($snapshot->workorder_id !== $entry->workorder_id || $snapshot->tdr_process_id !== $entry->tdr_process_id
                || $snapshot->tdrProcess?->tdrs_id !== $entry->tdrProcess?->tdrs_id) {
                throw ValidationException::withMessages(['result' => 'The WO or process link changed. Reload Check EC.']);
            }
            $revision = empty($data['revision_id']) ? null : $entry->revisions()->lockForUpdate()->findOrFail($data['revision_id']);
            $row = $this->inspect($entry, $revision);
            $result = $data['result'];
            if (!$row || !isset($row['options'][$result]) || !hash_equals($row['token'], $data['token'])) {
                throw ValidationException::withMessages(['result' => 'This decision or its supporting records changed. Reload Check EC and review again.']);
            }
            $record = $revision ?? $entry;
            $before = $record->only(['approval_number', 'approval_choice', 'status']);
            if (in_array($result, ['oem', 'customer'], true)) {
                $record->approval_choice = ['label' => self::LABELS[$result], 'action' => 'rejected'];
                if (EcRegisterEntry::legacyApprovalAction($record->approval_number) === 'rejected') {
                    $record->approval_number = null;
                }
                if (!$revision) $entry->status = 'rejected';
                EcRepairHold::guardDecision($entry, $revision);
                $record->version++;
                $record->save();
                EcRepairHold::notify($entry, $revision, $row['decision'], $actor);
            }
            $entry->recordEvent(self::EVENT, [
                'revision_id' => $revision?->id, 'tdr_id' => $row['part']?->id, 'scrap_id' => $row['scrapId'],
                'previous' => $row['decision'], 'result' => $result, 'label' => self::LABELS[$result],
                'reference' => trim($data['reference']), 'before' => $before,
                'after' => $record->only(array_keys($before)),
            ], $actor);
        }, 3);
    }
}
