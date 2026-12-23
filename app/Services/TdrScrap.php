<?php

namespace App\Services;

use App\Models\{Component, Necessary, StdProcess, Tdr, TdrProcess, User, Workorder};
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class TdrScrap
{
    /** Both dialogs and final validation use the same active, applicable ASSY list. */
    public static function assemblies(Tdr $part, bool $lockOrders = false): array
    {
        if (!$part->component?->np) {
            return [];
        }
        $wo = $part->workorder;
        $resolver = app(PartGroupCoverageResolver::class)->forSnapshot($wo);
        $ids = $resolver->replacementAssemblyIds($wo, $part->component_id);
        if (!$ids) {
            return [];
        }
        $heads = Component::whereKey($ids)->whereIn('manual_id', $wo->usedManualIds())->where('np', false)
            ->where('is_bush', false)->orderBy('ipl_num')->orderBy('id')->get();
        $allowed = app(WorkorderPartScopeResolver::class)->filterTdrComponents($heads, $wo);
        $branches = app(ManualIplBranchRuleResolver::class);
        $orders = $wo->tdrs()->orderNewRows()->where('necessaries_id', Necessary::where('name', 'Order New')->value('id'))
            ->whereNull('result_status')->whereNull('source_rule_id')
            ->where(fn ($query) => $query->whereNull('source_tdr_id')->orWhere('source_tdr_id', $part->id))
            ->with(['orderComponentAssembly', 'component', 'orderComponent'])
            ->orderBy('id')->when($lockOrders, fn ($query) => $query->lockForUpdate())->get();
        $legacy = $resolver->prlAssemblyOptions($wo, $orders);
        // One order can supply several serial numbers. Read the current allocations under
        // the WO lock when saving, even if the EC prompt was built in an earlier snapshot.
        $used = $wo->tdrs()->whereIn('replaced_by_tdr_id', $orders->modelKeys())
            ->when($lockOrders, fn ($query) => $query->lockForUpdate())
            ->get(['replaced_by_tdr_id', 'qty'])->groupBy('replaced_by_tdr_id')
            ->map(fn ($parts) => $parts->sum(fn ($row) => max(1, (int) $row->qty)));
        $byHead = $orders->groupBy(fn ($order) => $order->order_component_assembly_id
            ? ($legacy[$order->order_component_assembly_id]->component_id ?? null) : $order->order_component_id);

        return $allowed->filter(fn ($head) => filled($head->part_number)
            && StdProcess::stdRowEffMatchesUnit((string) $head->eff_code, (string) $wo->unit->eff_code)
            && $branches->allowsComponentForUnit($wo->unit, (string) $head->ipl_num, (int) $head->manual_id))
            ->map(function ($head) use ($byHead, $used, $part) {
                $orders = $byHead->get($head->id, collect());
                $free = $orders->map(fn ($order) => [
                    'id' => $order->id, 'archived' => !$order->orderComponent,
                    'available' => (int) $order->qty - $used->get($order->id, 0),
                ])->where('available', '>', 0)->sortBy('archived');
                $reuse = $free->firstWhere('available', '>=', max(1, (int) $part->qty));

                return [
                    'id' => $head->id, 'label' => $head->ipl_num.' · '.$head->part_number.' · '.$head->name,
                    'existing' => $orders->isNotEmpty(), 'reuse' => $reuse,
                    'partial' => !$reuse && $free->isNotEmpty(),
                ];
            })->values()->all();
    }

    public static function state(TdrProcess $step): string
    {
        if ($step->date_finish) {
            return 'Completed';
        }
        if ($step->hasAssignedExternalRo()) {
            return 'Awaiting return';
        }
        if ($step->date_start || $step->machiningWorkSteps->contains(fn ($work) => $work->date_start || $work->date_finish)) {
            return 'Interrupted';
        }

        return 'Cancelled';
    }

    public static function hasStarted(\Illuminate\Support\Collection $steps): bool
    {
        return $steps->contains(fn ($step) => self::state($step) !== 'Cancelled');
    }

    public static function guardOrderNew(Tdr $part): void
    {
        $part->assertActiveRoute();
        $rows = $part->tdrProcesses()->with(['machiningWorkSteps', 'processName'])->lockForUpdate()->get();
        EcScrap::guardTdr($part, $rows);
        if (self::hasStarted($rows)) {
            throw ValidationException::withMessages(['necessaries_id' => 'Work has started. Use Scrap Part in Part Processes to keep the repair history.']);
        }
    }

    public function record(Tdr $part, User $actor, array $data, ?array $ecDecision = null): Tdr
    {
        return DB::transaction(function () use ($part, $actor, $data, $ecDecision) {
            $wo = Workorder::lockForUpdate()->findOrFail($part->workorder_id);
            $part = $wo->tdrs()->lockForUpdate()->findOrFail($part->id);
            $part->assertActiveRoute();
            if (!$part->isComponentTdr() || !$part->component || $part->component->trashed()
                || $part->replaced_by_tdr_id || $wo->done_at || $wo->is_draft
                || $part->necessaries?->name === 'Order New') {
                throw ValidationException::withMessages(['part' => 'This part is not available for scrap.']);
            }

            $steps = $part->tdrProcesses()->with(['machiningWorkSteps', 'processName'])->lockForUpdate()->get();
            $trigger = $data['process_id'] ?? null;
            if ($trigger && !$steps->contains('id', $trigger)) {
                throw ValidationException::withMessages(['process_id' => 'Select an operation on this part.']);
            }
            if (!$ecDecision) {
                if ($trigger && $steps->find((int) $trigger)?->processName?->hasIdentity('EC')) {
                    throw ValidationException::withMessages(['part' => 'Please contact your manager or administrator.']);
                }
                EcScrap::guardTdr($part, $steps);
                if (!self::hasStarted($steps)) {
                    throw ValidationException::withMessages(['part' => 'Work has not started. Change Repair to Order New instead.']);
                }
            }
            $states = $steps->mapWithKeys(function ($step) {
                $state = self::state($step);
                // EC documents are retained even if the process row itself has no dates.
                if ($state === 'Cancelled' && $step->processName?->hasIdentity('EC')) {
                    $state = 'EC history';
                }
                return [$step->id => $state];
            });
            $replacement = null;
            if (($data['decision'] ?? 'scrap_only') === 'order_new') {
                $orderId = $part->component_id;
                if ($part->component->np) {
                    $choices = self::assemblies($part, true);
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
            }

            // The original owns the route, EC cards, dates, serial number and documents.
            $previousForms = $part->use_process_forms;
            $part->update([
                'result_status' => Tdr::RESULT_SCRAPPED, 'scrap_reason' => $data['scrap_reason'],
                'use_process_forms' => false, 'replaced_by_tdr_id' => $replacement?->id,
            ]);
            $scrapId = DB::table('tdr_scraps')->insertGetId([
                'previous_use_process_forms' => $previousForms,
                'replacement_origin' => match (true) {
                    !$replacement => 'none',
                    $replacement->wasRecentlyCreated => 'created',
                    !empty($archiveId) => 'restored',
                    default => 'existing',
                },
                'tdr_id' => $part->id, 'process_id' => $trigger, 'replacement_id' => $replacement?->id,
                'user_id' => $actor->id, 'scrapped_on' => $data['scrapped_on'] ?? today()->toDateString(),
                'reason' => $part->scrap_reason, 'process_states' => $states->toJson(),
            ] + ($ecDecision ?? []));
            activity()->performedOn($part)->causedBy($actor)
                ->withProperties(['scrap_id' => $scrapId, 'scrap_reason' => $part->scrap_reason])
                ->log('scrapped');

            return $part->setRelation('replacedByTdr', $replacement);
        }, 3);
    }
}
