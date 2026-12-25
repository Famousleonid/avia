<?php

namespace App\Services;

use App\Models\{EcRegisterEntry, Necessary, Tdr, User, Workorder};
use App\Notifications\NewMessageNotification;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class TdrUndoScrap
{
    private function permitted(User $actor, object $scrap): bool
    {
        if ($actor->roleIs('Admin')) {
            return true;
        }
        if (TdrScrapDetails::viaEc($scrap)) {
            return $actor->roleIs('Manager') && $actor->can('ec.access');
        }
        if ($actor->roleIs('Manager')) {
            return true;
        }
        if (!$scrap->user_id) {
            return false;
        }
        if ($actor->roleIs('Technician')) {
            return $actor->id === (int) $scrap->user_id;
        }

        // Use the scrap author's current team, even if the WO has been reassigned.
        return $actor->roleIs('Team Leader') && $actor->team_id !== null
            && User::whereKey($scrap->user_id)->where('team_id', $actor->team_id)->has('team')->exists();
    }

    public function prompt(Tdr $part, ?object $scrap, User $actor): ?array
    {
        if (!$scrap || $scrap->undone_at || !$part->isScrapped() || !$this->permitted($actor, $scrap)
            || $part->workorder->done_at || $part->workorder->is_draft) {
            return null;
        }
        $order = $part->replacedByTdr;
        if (($order?->id ?? 0) !== (int) $scrap->replacement_id || ($order && $order->workorder_id !== $part->workorder_id)) {
            return null;
        }

        return [
            'ec' => TdrScrapDetails::viaEc($scrap),
            'order' => $order,
            'protection' => $order ? $this->protection($part, $scrap, $order) : null,
        ];
    }

    private function protection(Tdr $part, object $scrap, Tdr $order, bool $lock = false): ?string
    {
        if ($scrap->replacement_origin !== 'created') {
            return match ($scrap->replacement_origin) {
                'restored' => 'Restored order. It will stay in Parts List.',
                'existing' => 'Existing order. Only this allocation will be released.',
                default => 'Order origin is unknown. The order will be kept.',
            };
        }
        if (!$order->isOrderNew() || $order->component_id !== $part->component_id
            || $order->qty != $part->qty || $order->source_tdr_id || $order->source_rule_id
            || $order->tdrProcesses()->exists()
            || $order->replacedParts()->where('id', '<>', $part->id)->exists()
            || DB::table('tdr_scraps')->where('replacement_id', $order->id)->where('id', '<>', $scrap->id)->exists()) {
            return 'Shared or modified order. It will be kept.';
        }
        $key = 'tdr:'.$order->id;
        $receipt = DB::table('workorder_part_receipts')->where('workorder_id', $part->workorder_id)
            ->where('row_key', $key)->when($lock, fn ($query) => $query->lockForUpdate())->first();
        if ($order->received || $receipt?->received || (int) $receipt?->received_qty > 0) {
            return 'A receipt has been recorded. The order and receipt will be kept.';
        }
        if (filled($order->po_num) || filled($receipt?->po_num)) {
            return 'A PO has been recorded. The order will be kept.';
        }
        if (DB::table('transfers')->where('tdr_id', $order->id)->orWhere('cloned_tdr_id', $order->id)->orWhere('receipt_row_key', $key)
            ->when($lock, fn ($query) => $query->lockForUpdate())->first()) {
            return 'A transfer is linked to this order. It will be kept.';
        }
        return null;
    }

    public function undo(Tdr $tdr, Request $request): array
    {
        $actor = $request->user();

        return DB::transaction(function () use ($tdr, $request, $actor) {
            $wo = Workorder::lockForUpdate()->findOrFail($tdr->workorder_id);
            $part = $wo->tdrs()->lockForUpdate()->findOrFail($tdr->id);
            $scrap = DB::table('tdr_scraps')->where('tdr_id', $part->id)->whereNull('undone_at')
                ->latest('id')->lockForUpdate()->first();
            abort_unless($part->isScrapped() && $scrap, 409, 'This scrap is no longer active.');
            abort_unless($this->permitted($actor, $scrap), 403);
            abort_if($wo->done_at || $wo->is_draft, 409, 'Undo requires an open work order.');
            $data = $request->validate([
                'scrap_id' => 'required|integer|min:1',
                'undo_reason' => 'required|string|max:1000',
                'order_action' => 'nullable|in:keep,remove',
            ]);
            abort_if((int) $data['scrap_id'] !== (int) $scrap->id
                || (int) $part->replaced_by_tdr_id !== (int) $scrap->replacement_id,
                409, 'The scrap or replacement changed. Reopen Part Processes.');
            $order = $scrap->replacement_id ? $wo->tdrs()->lockForUpdate()->findOrFail($scrap->replacement_id) : null;
            $canRemove = $order && !$this->protection($part, $scrap, $order, true);
            $action = $data['order_action'] ?? ($order ? 'keep' : 'none');
            if ($canRemove && empty($data['order_action'])) {
                throw ValidationException::withMessages(['order_action' => 'Choose whether to keep or remove the order.']);
            }
            if ($action === 'remove' && !$canRemove) {
                throw ValidationException::withMessages(['order_action' => 'This order must be kept. Reopen Part Processes.']);
            }
            $snapshot = ['serial_number' => $part->serial_number, 'component_id' => $part->component_id,
                'process_id' => $scrap->process_id, 'order' => $order?->getAttributes()];
            DB::table('tdr_scraps')->where('id', $scrap->id)->update([
                'undone_at' => now(), 'undone_by' => $actor->id, 'undo_reason' => trim($data['undo_reason']),
                'undo_order_action' => $action, 'undo_snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR),
                'replacement_id' => $action === 'remove' ? null : $scrap->replacement_id,
            ]);
            // The STD observer must see the retained purchase when the original returns to Repair.
            // Leave process rows intact, including any RO returns recorded since the scrap.
            $part->update([
                'result_status' => null, 'scrap_reason' => null, 'replaced_by_tdr_id' => null,
                'use_process_forms' => $scrap->previous_use_process_forms ?? $part->tdrProcesses()->exists(),
            ]);
            if ($action === 'remove') {
                // Removing an unused purchasing row must not trigger the WO-wide legacy EC cleanup.
                // The order snapshot and the user action are recorded in this same transaction.
                $order->deleteQuietly();
                app(WorkorderStdProcessItemsService::class)->rebuild($wo);
                $wo->update(['new_parts' => $wo->tdrs()->where('necessaries_id', Necessary::where('name', 'Order New')->value('id'))->exists()]);
            }
            $details = ['scrap_id' => $scrap->id, 'tdr_id' => $part->id, 'replacement_id' => $order?->id,
                'order_action' => $action, 'reason' => trim($data['undo_reason']), 'revision_id' => $scrap->ec_register_revision_id];
            activity()->performedOn($part)->causedBy($actor)->withProperties($details)->log('scrap undone');
            TdrScrapDetails::logCards($part, $part->tdrProcesses()->get(['id']), $actor, 'Scrap undone', $details, $scrap->ec_register_entry_id);
            if ($scrap->ec_register_entry_id) {
                $entry = EcRegisterEntry::where('workorder_id', $wo->id)->lockForUpdate()->findOrFail($scrap->ec_register_entry_id);
                $entry->recordEvent('Scrap undone', $details, $actor);
            }
            $text = 'WO '.$wo->number.' · P/N '.$part->component?->part_number.' · S/N '.($part->serial_number ?: '—')
                .'. Scrap undone. Review Part Processes.'.(TdrScrapDetails::viaEc($scrap) ? ' The EC decision is unchanged.' : '');
            if ($hold = EcRepairHold::forPart($part->id)) {
                $text .= ' '.$hold['label'].' · '.$hold['reference'].'. Do not resume work.';
            }
            $wo->user?->notifyNow(new NewMessageNotification(
                fromUserId: $actor->id, fromName: $actor->name, text: $text,
                url: route('tdrs.show', $wo).'#tdr-'.$part->id, type: 'workorder', event: 'part_scrap_undone',
                severity: 'warning', title: 'WO '.$wo->number.' · Scrap undone',
                payload: ['workorder_id' => $wo->id, 'tdr_id' => $part->id, 'order_action' => $action],
            ), ['database']);

            return ['success' => true, 'order_action' => $action];
        }, 3);
    }
}
