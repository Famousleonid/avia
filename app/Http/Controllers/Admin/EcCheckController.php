<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\EcLegacyDecisions;
use App\Services\EcTdrReconciliation;
use App\Services\EcWorkbookComparison;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use PhpOffice\PhpSpreadsheet\Reader\Exception as SpreadsheetReadException;

class EcCheckController extends Controller
{
    public function index(Request $request, EcTdrReconciliation $reconciliation): View
    {
        if ($request->query('source') === 'legacy') {
            return view('admin.ec.check.index', [
                'source' => 'legacy', 'decisions' => app(EcLegacyDecisions::class)->rows(),
            ]);
        }
        if ($request->query('source') === 'excel') {
            return view('admin.ec.check.index', ['source' => 'excel']);
        }

        return view('admin.ec.check.index', ['source' => 'tdr', 'rows' => $reconciliation->rows()]);
    }

    public function reviewLegacy(Request $request, int $entry, EcLegacyDecisions $review): RedirectResponse
    {
        $data = $request->validate([
            'revision_id' => 'nullable|integer|min:1',
            'token' => 'required|string|size:64',
            'result' => 'required|in:oem,customer,review,historical,scrapped',
            'reference' => 'required|string|max:500',
            'confirmed' => 'accepted',
        ]);
        $review->review($entry, $data, $request->user());

        return redirect()->route('ec.check.index', ['source' => 'legacy'])
            ->with('ec_legacy_saved', match ($data['result']) {
                'oem' => 'OEM decision recorded. Repair locked. Open Form 120 to record scrap.',
                'customer' => 'Customer decision recorded. Repair on hold. Review the disposition in Form 120.',
                default => 'Review logged in Activity. The decision and repair route are unchanged.',
            });
    }

    public function apply(Request $request, EcTdrReconciliation $reconciliation): RedirectResponse
    {
        $posted = $request->input('actions');
        if (is_string($posted)) {
            $request->merge(['actions' => json_decode($posted, true)]);
        }
        $data = $request->validate([
            'actions' => ['required', 'array', 'min:1', 'max:500'],
            'actions.*' => ['required', 'array:action,process_id,entry_id,version'],
            'actions.*.action' => ['required', 'in:create,create_another,link,restore'],
            'actions.*.process_id' => ['required_if:actions.*.action,create,create_another,link', 'integer', 'min:1'],
            'actions.*.entry_id' => ['required_if:actions.*.action,link,restore', 'integer', 'min:1'],
            'actions.*.version' => ['required_if:actions.*.action,link,restore', 'integer', 'min:1'],
        ]);
        $actions = array_map(fn ($action) => [
            'action' => $action['action'],
            'process_id' => (int) ($action['process_id'] ?? 0),
            'entry_id' => (int) ($action['entry_id'] ?? 0),
            'version' => (int) ($action['version'] ?? 0),
        ], $data['actions']);

        return redirect()->route('ec.check.index')->with('ec_check_applied', $reconciliation->apply($actions, $request->user()));
    }

    public function excel(Request $request, EcWorkbookComparison $comparison): View
    {
        $request->validate(['workbook' => ['required', 'file', 'mimes:xls,xlsx', 'max:5120']]);

        try {
            $rows = $comparison->preview($request->file('workbook')->getPathname());
        } catch (InvalidArgumentException|SpreadsheetReadException $exception) {
            throw ValidationException::withMessages([
                'workbook' => $exception instanceof InvalidArgumentException
                    ? $exception->getMessage()
                    : 'Choose a readable Form #120 .xls or .xlsx workbook.',
            ]);
        }

        return view('admin.ec.check.index', [
            'source' => 'excel',
            'filename' => $request->file('workbook')->getClientOriginalName(),
            'rows' => $rows,
        ]);
    }
}
