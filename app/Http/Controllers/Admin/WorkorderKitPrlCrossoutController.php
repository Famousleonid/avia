<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Component;
use App\Models\Workorder;
use App\Models\WorkorderKitPrlCrossout;
use App\Services\ManualIplBranchRuleResolver;
use App\Services\WorkorderPartScopeResolver;
use App\Support\BushingPrlGrouping;
use App\Models\Unit;
use App\Models\StdProcess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class WorkorderKitPrlCrossoutController extends Controller
{
    public function update(
        Request $request,
        Workorder $workorder,
        Component $component,
        ManualIplBranchRuleResolver $branchRules
    ): JsonResponse {
        $validated = $request->validate([
            'crossed_out' => ['required', 'boolean'],
        ]);

        $review = $request->route('form_type') === 'rpr';
        if ($review) {
            abort_unless($workorder->canEditStdReview($request->user()), 403);
            $available = app(TdrPrintFormController::class)->prlReviewRows($workorder)
                ->pluck('kit_component_options')->flatten(1)->contains(fn (array $option): bool =>
                    (int) $option['component_id'] === (int) $component->id && empty($option['controller_crossed_out']));
            abort_unless($available, 422, 'This position is no longer available for review. Reload the form.');

            return $this->saveCrossout($request, $workorder, $component, (bool) $validated['crossed_out'], 'rpr');
        }

        $workorder->loadMissing('unit');
        $available = app(WorkorderPartScopeResolver::class)->filterComponents(
            Component::whereIn('manual_id', $workorder->usedManualIds())->get(), $workorder
        )->filter(fn (Component $part): bool => $branchRules->allowsComponentForUnit(
            $workorder->unit, (string) $part->ipl_num, (int) $part->manual_id
        ));
        $isBushing = BushingPrlGrouping::candidates($available)->contains('id', $component->id);
        $belongsToKit = $workorder->isOverhaul()
            && $workorder->scope_type !== Unit::SCOPE_COMPONENT
            && StdProcess::stdRowEffMatchesUnit($component->eff_code, (string) ($workorder->unit->eff_code ?? ''))
            && $available->contains('id', $component->id)
            && ((bool) $component->kit || (bool) $component->kit_e || $isBushing)
            && in_array((int) $component->manual_id, $workorder->usedManualIds(), true)
            && $branchRules->allowsComponentForUnit(
                $workorder->unit,
                (string) ($component->ipl_num ?? ''),
                (int) $component->manual_id
            );

        if (! $belongsToKit) {
            throw ValidationException::withMessages([
                'component' => ['This component is not available in the selected workorder KIT.'],
            ]);
        }

        $crossedOut = (bool) $validated['crossed_out'];

        if ($isBushing) {
            $selection = app(\App\Services\WorkorderBushingSelection::class);
            $state = $selection->snapshot($workorder);
            $option = collect($state['groups'])->flatMap(fn ($group) => $group['options'])->firstWhere('id', $component->id);
            $selection->update($workorder, $component, [$component->id => [
                'selected' => !$crossedOut, 'qty' => $option['qty'],
                'do_not_order' => $crossedOut ? $option['do_not_order'] : false,
            ]], $state['revision']);
            return response()->json(['component_id' => $component->id, 'crossed_out' => $crossedOut]);
        }

        return $this->saveCrossout($request, $workorder, $component, $crossedOut, 'kit');
    }

    private function saveCrossout(Request $request, Workorder $workorder, Component $component, bool $crossedOut, string $formType): JsonResponse
    {
        $identity = ['workorder_id' => $workorder->id, 'component_id' => $component->id, 'form_type' => $formType];
        if ($crossedOut) {
            WorkorderKitPrlCrossout::upsert([$identity + ['created_by_user_id' => $request->user()?->id]],
                array_keys($identity), ['created_by_user_id']);
        } else {
            WorkorderKitPrlCrossout::where($identity)->delete();
        }

        return response()->json([
            'component_id' => (int) $component->id,
            'crossed_out' => $crossedOut,
            'message' => $crossedOut
                ? 'Position crossed out.'
                : 'Position restored.',
        ]);
    }
}
