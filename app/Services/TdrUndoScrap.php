<?php

namespace App\Services;

use App\Models\{EcRegisterEntry, Tdr, User, Workorder};
use App\Notifications\NewMessageNotification;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class TdrUndoScrap
{
    private function permitted(User $actor, object $scrap, Workorder $wo): bool
    {
        if (TdrScrapDetails::viaEc($scrap)) {
            return $actor->roleIs('Admin') || ($actor->roleIs('Manager') && $actor->can('ec.access'));
        }

        return TdrScrapDetails::canManage($actor, $wo);
    }

    public function prompt(Tdr $part, ?object $scrap, User $actor): ?array
    {
        if (!$scrap || $scrap->undone_at || !$part->isScrapped() || !$this->permitted($actor, $scrap, $part->workorder)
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
            'protection' => $order ? TdrScrapOrder::protection($part, $scrap, $order) : null,
        ];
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
            abort_unless($this->permitted($actor, $scrap, $wo), 403);
            abort_if($wo->done_at || $wo->is_draft, 409, 'Undo requires an open work order.');
            $data = $request->validate([
                'scrap_id' => 'required|integer|min:1',
                'version' => 'sometimes|integer|min:0',
                'undo_reason' => 'required|string|max:1000',
                'order_action' => 'nullable|in:keep,remove',
            ]);
            abort_if(isset($data['version']) && (int) $data['version'] !== count(json_decode($scrap->edit_history ?? '[]', true, 512, JSON_THROW_ON_ERROR)),
                409, 'The scrap record changed. Reopen Part Processes.');
            abort_if((int) $data['scrap_id'] !== (int) $scrap->id
                || (int) $part->replaced_by_tdr_id !== (int) $scrap->replacement_id,
                409, 'The scrap or replacement changed. Reopen Part Processes.');
            $order = $scrap->replacement_id ? $wo->tdrs()->lockForUpdate()->findOrFail($scrap->replacement_id) : null;
            $canRemove = $order && !TdrScrapOrder::protection($part, $scrap, $order, true);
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
                TdrScrapOrder::remove($wo, $order);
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
