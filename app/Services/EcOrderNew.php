<?php

namespace App\Services;

use App\Models\{EcRegisterEntry, EcRegisterRevision, Tdr, TdrProcess, User};
use Illuminate\Validation\ValidationException;

final class EcOrderNew
{
    public function __construct(private readonly EcStandaloneRegister $register)
    {
    }

    /** Called before changing the original part, under its TDR transaction and row lock. */
    public function closeRoute(Tdr $tdr, User $actor): void
    {
        $steps = $tdr->tdrProcesses()->with('processName')->lockForUpdate()->get();
        if ($steps->isEmpty()) {
            return;
        }

        $cards = EcRegisterEntry::whereIn('tdr_process_id', $steps->modelKeys())
            ->withExists(['events as standalone_managed' => EcRegisterEntry::standaloneCreationEvent(...)])
            ->orderBy('id')->lockForUpdate()->get()->keyBy('tdr_process_id');

        foreach ($steps as $step) {
            $card = $cards->get($step->id);
            if (!$card) {
                if ($step->ec_source_machining_id) {
                    $this->blocked();
                }
                continue;
            }
            if ($card->workorder_id !== $tdr->workorder_id) {
                $this->blocked();
            }
            if ($card->standalone_managed && $this->register->canCancelDraft($card)) {
                // Empty requests still have to be cancelled in Edit Machining.
                $this->register->archiveDraftFromTdr($step, $actor);
                continue;
            }
            $this->retain($card, $actor, $step, $tdr);
        }

        // The legacy automatic card may cover several parts. Never assign the
        // last part's P/N or S/N to a WO-level card without a precise link.
        if (!$tdr->usesStandaloneEc() && $steps->contains(fn ($step) => $step->processName?->hasIdentity('Machining (EC)'))) {
            $shared = EcRegisterEntry::where('workorder_id', $tdr->workorder_id)->whereNull('tdr_process_id')
                ->where('type', 'CONC')->managedByMachining()->forActiveRoutes()->lockForUpdate()->get();
            $otherRoutes = Tdr::where('workorder_id', $tdr->workorder_id)->whereKeyNot($tdr->id)
                ->where('standalone_ec_workflow', false)
                ->whereHas('tdrProcesses.processName', fn ($query) => $query->whereIdentityName('Machining (EC)'))
                ->exists();
            foreach ($shared as $card) {
                if (!$otherRoutes && !$this->register->canCancelDraft($card)) {
                    $this->retain($card, $actor);
                }
            }
        }

        foreach ($steps as $step) {
            if (!$step->delete()) {
                throw ValidationException::withMessages(['rows' => 'The repair route could not be closed.']);
            }
        }
    }

    private function retain(EcRegisterEntry $card, User $actor, ?TdrProcess $step = null, ?Tdr $tdr = null): void
    {
        $revision = $card->revisions()->orderByDesc('number')->lockForUpdate()->first();
        if (!$this->hasReply($card, $revision)) {
            if (!$actor->can('ec.access')) {
                $this->blocked();
            }
            throw ValidationException::withMessages(['rows' => 'Review the outstanding EC in Form #120 before switching to Order New.']);
        }

        $details = $card->only(['workorder_id', 'form_line', 'tdr_process_id']);
        $details['revision_id'] = $revision?->id;
        if ($step && $tdr) {
            $serial = EcRegisterEntry::knownSerial($tdr->serial_number);
            if (EcRegisterEntry::knownSerial($card->affected_serial_number) === null && $serial !== null) {
                $card->affected_serial_number = $serial;
            }
            $details['tdrs_id'] = $tdr->id;
            $details['component_id'] = $tdr->component_id;
            $details['serial_number'] = $tdr->serial_number;
            $details['process'] = $step->processName?->identityName();
            $details['description'] = $step->description;
            if ($lines = $step->ecRepairLines()) {
                $details['repair_lines'] = $lines;
            }
            if ($step->ec_source_specification_id) {
                $details['machining_id'] = $step->ec_source_machining_id;
                $details['specification_id'] = $step->ec_source_specification_id;
                $details['repair'] = $step->ecSourceSpecification?->process;
                $details['repair_description'] = $step->ecSourceMachining?->descriptionForSpecification($step->ec_source_specification_id);
            }
        }
        $card->recordEvent(EcRegisterEntry::ORDER_NEW_EVENT, $details, $actor);
        $card->tdr_process_id = null;
        $card->version++;
        $card->save();
    }

    private function hasReply(EcRegisterEntry $card, ?EcRegisterRevision $revision): bool
    {
        // Only the latest active submission counts. An older reply cannot settle a follow-up.
        $result = $revision ?? $card;
        if ($result->received_on || $result->issue_date
            || (!$revision && in_array($card->status, ['approved', 'rejected'], true))
            || in_array($result->approval_choice['action'] ?? null, ['approved', 'rejected'], true)
            || EcRegisterEntry::legacyApprovalAction($result->approval_number) === 'rejected') {
            return true;
        }

        $documents = $revision
            ? $card->revisionDocuments()->where('custom_properties->ec_register_revision_id', $revision->id)
            : $card->documents();

        return $documents->where('custom_properties->direction', 'received')->exists();
    }

    private function blocked(): never
    {
        throw ValidationException::withMessages(['rows' => 'To change this part to Order New, contact a manager or administrator.']);
    }
}
