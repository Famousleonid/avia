<?php

namespace App\Services;

use App\Models\{Necessary, Tdr, Workorder};
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class TdrScrapOrder
{
    /** Called by Scrap Part and Edit Scrap under the same WO and part locks. */
    public static function allocate(Workorder $wo, Tdr $part, array $data): array
    {
        $replacement = null;
        $orderId = $part->component_id;
        if ($part->component->np) {
            $choices = TdrScrap::assemblies($part, true);
            $orderId = (int) ($data['assembly_id'] ?? (count($choices) === 1 ? $choices[0]['id'] : 0));
            $choice = collect($choices)->firstWhere('id', $orderId);
            if (!$choice) {
                throw ValidationException::withMessages(['assembly_id' => 'Select an eligible replacement assembly for this NP part.']);
            }
            $reuse = $choice['reuse'];
            if ($choice['partial']) {
                throw ValidationException::withMessages(['assembly_id' => 'Only part of this quantity is available. Check Parts List before scrapping.']);
            }
            if (isset($data['expected_order_id']) && (int) $data['expected_order_id'] !== ($reuse['id'] ?? 0)) {
                throw ValidationException::withMessages(['assembly_id' => 'The available order changed. Reopen Scrap Part.']);
            }
            $archiveId = !empty($reuse['archived']) ? $reuse['id'] : 0;
            if ($archiveId !== (int) ($data['confirm_archived_order'] ?? 0)) {
                throw ValidationException::withMessages(['confirm_archived_order' => 'Verify the archived order before using it.']);
            }
            if ($reuse) {
                $replacement = $wo->tdrs()->orderNewRows()->lockForUpdate()->findOrFail($reuse['id']);
                if ($archiveId) {
                    // Switch only the purchasing reference. Retain original IPL, PO, receipt key and quantity.
                    $replacement->update(['order_component_id' => $orderId, 'order_component_assembly_id' => null]);
                }
            }
        } elseif (!empty($data['assembly_id']) || isset($data['expected_order_id']) || isset($data['confirm_archived_order'])) {
            throw ValidationException::withMessages(['assembly_id' => 'This part is ordered directly. Reopen Scrap Part.']);
        }
        $replacement ??= Tdr::create([
            'workorder_id' => $wo->id, 'tdr_type' => Tdr::TYPE_ORDER_NEW,
            'component_id' => $part->component_id, 'order_component_id' => $orderId,
            'codes_id' => $part->codes_id, 'necessaries_id' => Necessary::where('name', 'Order New')->firstOrFail()->id,
            'qty' => max(1, (int) $part->qty), 'use_tdr' => true, 'use_process_forms' => false,
            'description' => mb_substr($data['scrap_reason'], 0, 255),
        ]);
        $wo->update(['new_parts' => true]);
        return [$replacement, $replacement->wasRecentlyCreated ? 'created' : (!empty($archiveId) ? 'restored' : 'existing')];
    }

    /** Change procurement only. The scrap remains active and retains its author and route. */
    public static function revise(Workorder $wo, Tdr $part, object $scrap, array $data): ?array
    {
        $current = $scrap->replacement_id ? 'order_new' : 'scrap_only';
        $target = $data['decision'] ?? $current;
        $hasOptions = isset($data['assembly_id']) || isset($data['expected_order_id'])
            || isset($data['confirm_archived_order']) || isset($data['remove_order_id']) || isset($data['release_order_id']);
        if ($target === $current && !$hasOptions) {
            return null;
        }
        if ($target === $current || TdrScrapDetails::viaEc($scrap)) {
            throw ValidationException::withMessages(['decision' => 'This replacement cannot be changed here.']);
        }
        abort_if((int) $part->replaced_by_tdr_id !== (int) $scrap->replacement_id, 409,
            'The replacement changed. Reopen Part Processes.');

        $remove = false;
        if ($target === 'order_new') {
            if (!$part->component || $part->component->trashed()
                || ($part->component->np && (!isset($data['assembly_id']) || !isset($data['expected_order_id'])))) {
                throw ValidationException::withMessages(['assembly_id' => 'Check the replacement part and assembly.']);
            }
            [$order, $origin] = self::allocate($wo, $part, $data);
            $replacementId = $order->id;
            $action = $origin;
        } else {
            $order = $wo->tdrs()->lockForUpdate()->findOrFail($scrap->replacement_id);
            $remove = !in_array($scrap->replacement_origin, ['existing', 'restored'], true);
            $field = $remove ? 'remove_order_id' : 'release_order_id';
            if ((int) ($data[$field] ?? 0) !== $order->id || isset($data['remove_order_id'], $data['release_order_id'])) {
                throw ValidationException::withMessages(['decision' => 'Confirm the action for the current replacement.']);
            }
            if ($remove && ($reason = self::protection($part, $scrap, $order, true))) {
                throw ValidationException::withMessages(['decision' => $reason]);
            }
            $action = $remove ? 'removed' : 'released';
            $replacementId = null;
            $origin = 'none';
        }

        $audit = [
            'before' => $current, 'after' => $target, 'action' => $action,
            'order_id' => $order->id, 'part_number' => $order->orderComponent?->part_number,
            'qty' => $part->qty, 'previous_origin' => $scrap->replacement_origin,
        ];
        DB::table('tdr_scraps')->where('id', $scrap->id)->update([
            'replacement_id' => $replacementId, 'replacement_origin' => $origin,
        ]);
        $part->update(['replaced_by_tdr_id' => $replacementId]);
        if ($remove) {
            $audit['removed_order'] = $order->getAttributes();
            self::remove($wo, $order);
        }
        return $audit;
    }

    public static function protection(Tdr $part, object $scrap, Tdr $order, bool $lock = false): ?string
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

    /** Only after protection has been rechecked and both references released. */
    public static function remove(Workorder $wo, Tdr $order): void
    {
        // Removing an unused purchasing row must not trigger the WO-wide legacy EC cleanup.
        // The order snapshot and the user action are recorded in this same transaction.
        $order->deleteQuietly();
        app(WorkorderStdProcessItemsService::class)->rebuild($wo);
        $wo->update(['new_parts' => $wo->tdrs()->where('necessaries_id', Necessary::where('name', 'Order New')->value('id'))->exists()]);
    }
}
