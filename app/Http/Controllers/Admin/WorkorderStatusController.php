<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\{Customer, UserUiSetting, Workorder};
use App\Services\WorkorderStatus;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class WorkorderStatusController extends Controller
{
    private const SORT_MODES = ['remaining', 'ecd'];

    public function efficiency(Request $request, \App\Services\WorkorderEfficiency $efficiency)
    {
        $data = $request->validate(['part_number' => ['nullable', 'string', 'max:255']]);
        return view('admin.workorders.efficiency', $efficiency->report($data['part_number'] ?? null));
    }

    public function updateCompletionDate(Request $request, Workorder $workorder, WorkorderStatus $status)
    {
        abort_unless($request->user()?->roleIs(['Admin', 'Manager']), 403);
        $data = $request->validate([
            'expected_completion_date' => ['present', 'nullable', 'date_format:d/M/Y'],
        ]);
        $workorder->expected_completion_date = parse_project_date($data['expected_completion_date']);
        $workorder->save();

        return response()->json([
            'date' => format_project_date($workorder->expected_completion_date),
            'ecd_history' => $status->completionDateHistory([$workorder->id])->get($workorder->id),
            'ecd_tone' => $status->manualEcdTone($workorder->expected_completion_date),
        ]);
    }

    public function panel(Request $request, Workorder $workorder, string $section, WorkorderStatus $status)
    {
        abort_unless($request->user()?->roleIs(['Admin', 'Manager']), 403);

        if ($section === 'processes') {
            $card = $status->processDetails($workorder);
            $ecCount = $card['ec']->count();
            $ecRequired = $card['ec_required'];
            $panels = [
                'processes' => [
                    'html' => view('admin.workorders.partials.status-processes', ['card' => $card, 'rows' => $card['processes']])->render(),
                    'counts' => ['total' => $card['process_total_qty'], 'unfinished' => $card['unfinished_qty']],
                    'progress' => view('admin.workorders.partials.status-quantity-progress', $card['operation_progress'] + [
                        'label' => 'Total operations / completed operations in the displayed routes',
                    ])->render(),
                ],
                'ec' => [
                    'html' => view('admin.workorders.partials.status-ec', ['rows' => $card['ec'], 'required' => $ecRequired])->render(),
                    'counts' => [
                        'ec' => $ecCount,
                        'ec_label' => $ecCount ?: ($ecRequired ? 'Required' : ''),
                        'ec_na' => $ecRequired ? '' : 'N/A',
                    ],
                ],
            ];
        } elseif ($section === 'parts') {
            $card = $status->replacementParts($workorder, includeQuantum: true);
            $panels = ['parts' => [
                'html' => view('admin.workorders.partials.status-parts', [
                    'rows' => $card['parts'], 'kitProgress' => $card['kit_reserve_progress'], 'prlProgress' => $card['prl_reserve_progress'],
                    'reserveExportedAt' => $card['reserve_exported_at'], 'purchaseOrders' => $card['purchase_orders'],
                ])->render(),
                'counts' => ['ordered' => $card['ordered_qty'], 'missing' => $card['missing_qty']],
                'progress' => view('admin.workorders.partials.status-quantity-progress', $card['reserve_progress'] + [
                    'label' => 'Ordered / quantity covered by Quantum reserve',
                ])->render(),
            ]];
        } else {
            abort_unless($section === 'forecast' && $workorder->approve_at, 404);
            $card = $status->forecastDetails($workorder);
            $date = $card['isd'];
            $panels = ['forecast' => [
                'html' => view('admin.workorders.partials.status-forecast', ['card' => $card, 'wo' => $workorder])->render(),
                'days' => $card['duration_days'],
                'date' => format_project_date($date),
                'last_return' => format_project_date($card['last_return']),
                'tone' => $date?->lt(today()) ? 'overdue' : ($date?->lte(today()->addDays(14)) ? 'soon' : 'future'),
            ]];
        }

        return response()->json(['panels' => $panels], 200, ['Cache-Control' => 'no-store']);
    }

    public function index(Request $request, WorkorderStatus $status)
    {
        abort_unless($request->user()?->roleIs(['Admin', 'Manager']), 403);
        $json = $request->wantsJson();
        $saved = UserUiSetting::where('user_id', $request->user()->id)
            ->where('scope', 'wo-status')->where('key', 'state')->value('value');
        $saved = is_array($saved) ? $saved : [];
        $savedFilters = is_array($saved['filters'] ?? null) ? $saved['filters'] : [];
        $savedSort = $savedFilters['sort'] ?? null;
        if (!in_array($savedSort, self::SORT_MODES, true)) $savedSort = null;
        // Restore on the server so the first screen already contains the user's results.
        if (!$json && !$request->hasAny(['customer_id', 'workorder_id', 'number', 'state', 'sort'])) {
            $customer = $savedFilters['customer_id'] ?? null;
            $request->merge([
                'customer_id' => is_scalar($customer) && Customer::whereKey($customer)->exists() ? $customer : null,
                'number' => substr(preg_replace('/\D/', '', is_scalar($savedFilters['number'] ?? null) ? (string) $savedFilters['number'] : ''), 0, 20),
                'state' => $this->normalizeStates($savedFilters['state'] ?? 'active'),
                'sort' => $savedSort,
            ]);
        }
        $filters = $request->validate([
            'customer_id' => ['nullable', 'integer', 'exists:customers,id'],
            'workorder_id' => ['nullable', 'integer', 'exists:workorders,id'],
            'number' => ['nullable', 'string', 'max:20', 'regex:/^[wW\s\d]*$/'],
            'page' => ['nullable', 'integer', 'min:1'],
            'state' => ['nullable', 'string', 'max:100', 'regex:/^(all|active|approved|completed)(,(all|active|approved|completed))*$/'],
            'sort' => ['nullable', Rule::in(self::SORT_MODES)],
        ]);
        $query = Workorder::query()->when($filters['customer_id'] ?? null, fn ($q, $id) => $q->where('customer_id', $id));
        $query->when($filters['workorder_id'] ?? null, fn ($q, $id) => $q->whereKey($id));
        $number = preg_replace('/\D/', '', $filters['number'] ?? '');
        if ($number !== '') $query->where('number', 'like', '%'.$number.'%');
        $states = $this->normalizeStates(array_key_exists('state', $filters) ? $filters['state'] : 'active');
        if ($states !== 'all') {
            $selectedStates = explode(',', $states);
            if (in_array('active', $selectedStates, true)) $query->whereNull('done_at');
            if (in_array('approved', $selectedStates, true)) $query->whereNotNull('approve_at');
        }
        $selectedNumber = $number ?: (($filters['workorder_id'] ?? null) ? Workorder::whereKey($filters['workorder_id'])->value('number') : '');
        $activeFilters = ['customer_id' => (string) ($filters['customer_id'] ?? ''), 'number' => (string) $selectedNumber, 'state' => $states];
        $sort = $filters['sort'] ?? null;
        if ($sort) $activeFilters['sort'] = $sort;
        $matchesSaved = $activeFilters === [
            'customer_id' => (string) ($savedFilters['customer_id'] ?? ''),
            'number' => preg_replace('/\D/', '', is_scalar($savedFilters['number'] ?? null) ? (string) $savedFilters['number'] : ''),
            'state' => $this->normalizeStates($savedFilters['state'] ?? 'active'),
        ] + ($savedSort ? ['sort' => $savedSort] : []);
        $uiState = !$json && $matchesSaved ? $saved : [];
        $uiState['filters'] = $activeFilters;
        unset($uiState['pages'], $uiState['lastWorkorder']);
        $uiState['scroll'] = ['left' => (int) ($uiState['scroll']['left'] ?? 0)];
        $page = $json ? (int) ($filters['page'] ?? 1) : 1;
        $processProgress = null;
        if ($sort === 'remaining') {
            $processProgress = $status->processProgress((clone $query)->get([
                'id', 'scope_type', 'unit_id', 'instruction_id', 'is_draft', 'std_workflow_version',
                'scope_part_group_option_id', 'modified_scope_part_group_option_id', 'not_used_manual_ids',
            ]))
                ->filter(fn ($progress) => $progress['has_processes']);
            $query->whereIntegerInRaw('workorders.id', $processProgress->keys()->all());
            $nonzero = $processProgress->map(fn ($progress) => $progress['total_remaining'])->filter();
            if ($nonzero->isNotEmpty()) {
                $query->orderByRaw('CASE workorders.id '.$nonzero->map(fn () => 'WHEN ? THEN ?')->implode(' ').' ELSE 0 END',
                    $nonzero->flatMap(fn ($count, $id) => [$id, $count])->all());
            }
        } elseif ($sort === 'ecd') {
            $query->orderByRaw('workorders.expected_completion_date IS NULL')
                ->orderBy('workorders.expected_completion_date');
        }
        $workorders = $query->with(['customer', 'unit:id,part_number'])->orderByDesc('number')->orderByDesc('id')
            ->paginate(15, ['*'], 'page', $page)
            ->appends(array_filter($activeFilters, fn ($value) => $value !== ''));
        $nextUrl = $workorders->nextPageUrl();
        $cards = $status->summaries($workorders->getCollection(), $processProgress);
        if ($json) {
            return response()->json([
                'html' => view('admin.workorders.partials.status-cards', compact('cards'))->render(),
                'next' => $nextUrl,
                'total' => $workorders->total(),
            ]);
        }
        $customers = Customer::orderBy('name')->get(['id', 'name']);
        return view('admin.workorders.status', compact('workorders', 'cards', 'customers', 'selectedNumber', 'uiState', 'nextUrl'));
    }
    private function normalizeStates($value): string
    {
        $selected = is_string($value) ? explode(',', $value) : [];
        if (in_array('all', $selected, true)) return 'all';
        // Drop the retired Completed option, including previously saved filters.
        $selected = array_values(array_intersect(['active', 'approved'], $selected));
        return $selected ? implode(',', $selected) : 'all';
    }
}
