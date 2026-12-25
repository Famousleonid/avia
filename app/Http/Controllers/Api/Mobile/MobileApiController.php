<?php

namespace App\Http\Controllers\Api\Mobile;

use App\Services\EcDocumentLibrary;

use App\Http\Controllers\Admin\MachiningController as AdminMachiningController;
use App\Http\Controllers\Admin\LogCardController;
use App\Http\Controllers\Admin\TdrProcessController;
use App\Http\Controllers\Controller;
use App\Http\Requests\UpdateProfileRequest;
use App\Models\Code;
use App\Models\Component;
use App\Models\ComponentAssembly;
use App\Models\Condition;
use App\Models\Customer;
use App\Models\GeneralTask;
use App\Models\Instruction;
use App\Models\LogCard;
use App\Models\Main;
use App\Models\Material;
use App\Models\Manual;
use App\Models\ManualPartGroup;
use App\Models\MobileApiToken;
use App\Models\Necessary;
use App\Models\MachiningWorkStep;
use App\Models\Paint;
use App\Models\Process;
use App\Models\ProcessName;
use App\Models\Task;
use App\Models\Tdr;
use App\Models\TdrProcess;
use App\Models\WorkorderStdProcess;
use App\Models\Team;
use App\Models\Unit;
use App\Models\User;
use App\Models\WoBushingBatch;
use App\Models\WoBushingProcess;
use App\Models\Workorder;
use App\Services\Workorders\FinalInspectionCompletion;
use App\Notifications\NewMessageNotification;
use App\Services\Auth\CredentialRateLimiter;
use App\Services\Auth\UserPasswordService;
use App\Services\MachiningListingRowsBuilder;
use App\Services\LogCardTdrAccessService;
use App\Services\ManualIplBranchRuleResolver;
use App\Services\ManualPartGroupCompositionResolver;
use App\Services\LogCardAssemblyIdentity;
use App\Services\Media\MobileLandscapePhotoProcessor;
use App\Services\Media\WorkorderPhotoStorageService;
use App\Services\MobileReviewAccess;
use App\Services\PaintIndexRowsBuilder;
use App\Services\WorkorderNotifyService;
use App\Services\Workorders\WorkorderVisibilityService;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

class MobileApiController extends Controller
{
    public function publicAppConfig(): JsonResponse
    {
        $forgotPasswordUrl = \Illuminate\Support\Facades\Route::has('password.request')
            ? route('password.request')
            : null;

        return $this->ok([
            'app' => [
                'name' => (string) config('app.name', 'Aviatechnik'),
                'bundle_display_name' => (string) config('app.name', 'Aviatechnik'),
                'theme' => 'dark',
                'logo' => [
                    'favicon_url' => asset('img/favicon.webp'),
                    'hero_image_url' => asset('img/avia190.png'),
                ],
                'background' => [
                    'gradient_start' => 'blue',
                    'gradient_end' => 'deepskyblue',
                    'hero_image_mobile_width' => 300,
                    'hero_image_desktop_width' => 700,
                ],
            ],
            'auth' => [
                'login_title' => 'Login',
                'email_label' => 'Email Address',
                'password_label' => 'Password',
                'submit_label' => 'Login',
                'remember_me_supported' => true,
                'remember_me_mode' => 'client_token_persistence',
                'forgot_password_supported' => true,
                'forgot_password_url' => $forgotPasswordUrl,
                'show_close_button' => true,
            ],
            'launch' => [
                'show_splash' => true,
                'initial_route' => 'login',
            ],
        ]);
    }

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
            'device_name' => ['nullable', 'string', 'max:255'],
        ]);

        $rateLimiter = app(CredentialRateLimiter::class);
        if ($rateLimiter->loginLocked($data['email'], $request)) {
            return $this->fail('Too many login attempts. Try again later.', 429);
        }

        $user = User::query()
            ->with(['role', 'team'])
            ->where('email', $data['email'])
            ->first();

        if (! $user || ! Hash::check($data['password'], $user->password) || ! $user->hasVerifiedEmail()) {
            $rateLimiter->hitLogin($data['email'], $request);

            return $this->fail('Invalid credentials.', 422, [
                'email' => ['Invalid credentials.'],
            ]);
        }

        $rateLimiter->clearLogin($data['email'], $request);

        $plainToken = Str::random(80);
        MobileApiToken::query()->create([
            'user_id' => $user->id,
            'name' => $data['device_name'] ?? 'iOS device',
            'token_hash' => MobileApiToken::hashPlainTextToken($plainToken),
        ]);

        return $this->ok([
            'token' => $plainToken,
            'user' => $this->userPayload($user),
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->attributes->get('mobile_api_token')?->delete();

        return $this->ok(null, [], 'Logged out.');
    }

    /* ── log card (mobile fill) ────────────────────────────────────── */

    public function logCard(Request $request, int $workorderId): JsonResponse
    {
        $workorder = $this->findWorkorder($workorderId, ['unit.manual']);
        $access = app(LogCardTdrAccessService::class)->forWorkorder($workorder, $request->user());
        $logCard = LogCard::query()->where('workorder_id', $workorder->id)->first();
        $rows = $this->decodeMobileLogCardRows($logCard);
        if ($this->usesDesktopLogCardPositions($workorder, $logCard)) {
            $access = ['read_only' => true, 'message' => __('Use the desktop Log Card to edit child positions.')];
        }

        $componentIds = collect($rows)
            ->filter(fn ($r) => is_array($r) && ! empty($r['component_id']))
            ->map(fn ($r) => (int) $r['component_id'])
            ->unique()
            ->values();
        $components = Component::query()
            ->with(['manual:id,number,title', 'assemblies'])
            ->whereIn('id', $componentIds)
            ->get()
            ->keyBy('id');

        $missingCode = Code::missing();
        $orderNew = Necessary::query()->where('name', 'Order New')->first();
        $tdrByComponent = Tdr::query()
            ->where('workorder_id', $workorder->id)
            ->whereIn('component_id', $componentIds)
            ->with(['codes', 'necessaries'])
            ->get()
            ->groupBy('component_id')
            ->map(fn ($items) => $items->first());

        // Variant candidates: same manual, same IPL suffix group (desktop rule),
        // annotated with unit branch-rule permission.
        $resolver = app(ManualIplBranchRuleResolver::class);
        $primaryManualId = (int) ($workorder->unit->manual_id ?? 0);
        $manualIds = $components->pluck('manual_id')->map(fn ($id) => (int) $id)->filter()->unique()->values();
        $groupComponents = Component::query()
            ->with('assemblies')
            ->whereIn('manual_id', $manualIds)
            ->where('log_card', 1)
            ->get(['id', 'name', 'part_number', 'ipl_num', 'manual_id', 'units_assy', 'assy_part_number', 'assy_ipl_num']);
        $groupComponents = app(\App\Services\WorkorderPartScopeResolver::class)
            ->filterComponents($groupComponents, $workorder)
            ->groupBy(fn (Component $c) => $c->manual_id . '|' . $this->mobileLogCardGroupKey((string) $c->ipl_num));

        $rows = app(\App\Services\ManualLogCardOrder::class)->displayRows($rows, $workorder);
        $assemblyChoices = app(LogCardAssemblyIdentity::class)->assemblyChoicesByComponent(
            ManualPartGroup::with('options.coverages')->whereIn('manual_id', $manualIds)->get(), $components, $workorder
        );
        $payloadRows = collect($rows)->map(function ($row, $index) use (
            $components, $tdrByComponent, $missingCode, $orderNew, $groupComponents, $resolver, $workorder, $primaryManualId, $assemblyChoices
        ) {
            if (! is_array($row)) {
                return null;
            }
            if (($row['row_type'] ?? '') === 'manual') {
                return [
                    'index' => $index,
                    'kind' => 'manual',
                    'label' => \App\Services\LogCardChildPositions::missing($row)
                        ? \App\Services\LogCardChildPositions::label($row) : (string) ($row['manual_label'] ?? ''),
                ];
            }
            $component = $components->get((int) ($row['component_id'] ?? 0));

            $hint = null;
            $tdr = $component ? $tdrByComponent->get($component->id) : null;
            if ($tdr) {
                if ($tdr->codes && $missingCode && (int) $tdr->codes->id === (int) $missingCode->id) {
                    $hint = ['code_id' => (int) $missingCode->id, 'label' => (string) $missingCode->name, 'kind' => 'missing'];
                } elseif ($tdr->necessaries && $orderNew && (int) $tdr->necessaries->id === (int) $orderNew->id && $tdr->codes) {
                    $hint = ['code_id' => (int) $tdr->codes->id, 'label' => (string) $tdr->codes->name, 'kind' => 'order_new'];
                }
            }

            $iplGroup = (string) ($row['ipl_group'] ?? '');
            $variants = [];
            if ($component && $iplGroup !== '') {
                $groupKey = $component->manual_id . '|' . $iplGroup;
                $candidates = $groupComponents->get($groupKey, collect())
                    ->filter(fn (Component $c) => $c->logCardUnitCount() === 1);
                if ($candidates->count() > 1) {
                    $variants = $candidates->sortBy('ipl_num')->map(fn (Component $c) => array_merge(
                        $this->mobileLogCardComponentPayload($c),
                        [
                        'allowed' => (int) $c->manual_id !== $primaryManualId
                            || ! $workorder->unit
                            || $resolver->allowsComponentForUnit($workorder->unit, (string) $c->ipl_num, $primaryManualId),
                        ]
                    ))->values()->all();
                }
            }

            $componentPayload = $component ? $this->mobileLogCardComponentPayload($component) : null;
            if ($componentPayload && filled($row['log_card_position'] ?? null)) {
                $componentPayload['name'] = \App\Services\LogCardChildPositions::description($row, (string) $componentPayload['name']);
            }

            return [
                'index' => $index,
                'kind' => 'component',
                'component' => $componentPayload,
                'manual_id' => (int) ($row['manual_id'] ?? ($component?->manual_id ?? 0)) ?: null,
                'ipl_group' => $iplGroup,
                'included' => (string) ($row['included'] ?? '1') === '1',
                'serial_number' => (string) ($row['serial_number'] ?? ''),
                'assy_serial_number' => (string) ($row['assy_serial_number'] ?? ''),
                'reason' => (string) ($row['reason'] ?? ''),
                'new_serial_number' => (string) ($row['new_serial_number'] ?? ''),
                'component_assembly_id' => (int) ($row['component_assembly_id'] ?? 0) ?: null,
                'assy_option_id' => (int) ($row['assy_option_id'] ?? 0) ?: null,
                'assy_selection_explicit' => (string) ($row['assy_selection_explicit'] ?? '0') === '1',
                'assembly_choices' => $assemblyChoices[(int) ($component?->id ?? 0)] ?? [],
                'assy_part_number' => (string) ($row['assy_part_number'] ?? ''),
                'assy_ipl_num' => (string) ($row['assy_ipl_num'] ?? ''),
                'units_assy' => (string) ($row['units_assy'] ?? ''),
                'unit_index' => (int) ($row['unit_index'] ?? 0) ?: null,
                'hint' => $hint,
                'variants' => $variants,
            ];
        })->filter()->values();

        return $this->ok([
            'exists' => (bool) $logCard,
            'log_card_id' => $logCard?->id,
            'workorder' => $this->workorderMiniPayload($workorder),
            'read_only' => (bool) ($access['read_only'] ?? false),
            'can_edit' => ! (bool) ($access['read_only'] ?? false),
            'read_only_message' => $access['message'] ?? null,
            'codes' => Code::query()->orderBy('name')->get(['id', 'name'])
                ->map(fn (Code $c) => ['id' => (int) $c->id, 'name' => (string) $c->name])->values(),
            'rows' => $payloadRows,
        ]);
    }

    /** Blank-card template: variant groups + separate rows, unit-filtered
     *  exactly like the desktop create form. */
    public function logCardTemplate(Request $request, int $workorderId): JsonResponse
    {
        $data = $request->validate([
            'manual_id' => ['nullable', 'integer', 'exists:manuals,id'],
            'append_only' => ['nullable', 'boolean'],
        ]);
        $workorder = $this->findWorkorder($workorderId, ['unit.manual']);
        $access = app(LogCardTdrAccessService::class)->forWorkorder($workorder, $request->user());
        $logCard = LogCard::query()->where('workorder_id', $workorder->id)->first();
        $exists = (bool) $logCard;
        if ($this->usesDesktopLogCardPositions($workorder, $logCard)) {
            $access = ['read_only' => true, 'message' => __('Use the desktop Log Card to edit child positions.')];
        }

        $primaryManualId = (int) ($workorder->unit->manual_id ?? 0);
        $manualId = (int) ($data['manual_id'] ?? $primaryManualId);
        $usedManualIds = $workorder->usedManualIds();
        abort_unless(in_array($manualId, $usedManualIds, true), 422, 'Manual is not used by this Workorder.');
        $manual = Manual::query()->find($manualId);
        $resolver = app(ManualIplBranchRuleResolver::class);

        $components = Component::query()
            ->with('assemblies')
            ->where('manual_id', $manualId)
            ->where('log_card', 1)
            ->orderBy('ipl_num')
            ->get()
            ->filter(fn (Component $c) => $manualId !== $primaryManualId
                || ! $workorder->unit
                || $resolver->allowsComponentForUnit($workorder->unit, (string) $c->ipl_num, $manualId))
            ->values();
        $components = app(\App\Services\WorkorderPartScopeResolver::class)
            ->filterComponents($components, $workorder);

        $missingCode = Code::missing();
        $orderNew = Necessary::query()->where('name', 'Order New')->first();
        $tdrByComponent = Tdr::query()
            ->where('workorder_id', $workorder->id)
            ->whereIn('component_id', $components->pluck('id'))
            ->with(['codes', 'necessaries'])
            ->get()
            ->groupBy('component_id')
            ->map(fn ($items) => $items->first());

        $hintFor = function (Component $c) use ($tdrByComponent, $missingCode, $orderNew) {
            $tdr = $tdrByComponent->get($c->id);
            if (! $tdr) {
                return null;
            }
            if ($tdr->codes && $missingCode && (int) $tdr->codes->id === (int) $missingCode->id) {
                return ['code_id' => (int) $missingCode->id, 'label' => (string) $missingCode->name, 'kind' => 'missing'];
            }
            if ($tdr->necessaries && $orderNew && (int) $tdr->necessaries->id === (int) $orderNew->id && $tdr->codes) {
                return ['code_id' => (int) $tdr->codes->id, 'label' => (string) $tdr->codes->name, 'kind' => 'order_new'];
            }

            return null;
        };

        // Expose catalogue identity also for standalone and Qty > 1 rows so the
        // mobile web picker can offer bare hardware without guessing from names.
        $catalogGroups = ManualPartGroup::with('options.coverages')->where('manual_id', $manualId)->get();
        $assemblyComponentIds = $catalogGroups->where('type', ManualPartGroup::TYPE_ASSY)
            ->flatMap(fn ($group) => $group->options->pluck('component_id'))->filter()->map(fn ($id) => (int) $id)->unique();
        $componentPayload = fn (Component $c) => array_merge(
            $this->mobileLogCardComponentPayload($c),
            ['hint' => $hintFor($c), 'is_assy_part' => $assemblyComponentIds->contains((int) $c->id)]
        );

        [$assyGroups, $assyGroupedComponentIds] = $this->mobileLogCardAssyGroups(
            $manualId,
            $components,
            $componentPayload,
            $workorder
        );
        $components = $components->sort(fn ($a, $b) => strnatcasecmp($a->part_number, $b->part_number)
            ?: \App\Models\StdProcess::compareIplValues($a->ipl_num, $b->ipl_num))->values();
        $draftGroups = app(\App\Services\LogCardDraftChoiceGroups::class)->merge(
            $components,
            $assyGroups->map(fn ($group) => [
                'group' => (object) ['id' => $group['group_id']],
                'choices' => collect($group['choices'])->map(fn ($choice) => $choice + [
                    'component' => $components->firstWhere('id', $choice['component_id']),
                ]),
            ]),
            $catalogGroups
        );
        $choiceGroups = $draftGroups->map(fn ($group) => [
            'group_key' => $group['group_key'],
            'group_id' => $group['choices']->pluck('manual_part_group_id')->unique()->count() === 1
                ? $group['choices']->first()['manual_part_group_id'] : null,
            'selection_type' => $group['choices']->count() > 1 ? 'radio' : 'single',
            'choices' => $group['choices']->map(function ($choice) use ($componentPayload) {
                $component = $componentPayload($choice['component']);
                $payload = array_merge($component, $choice);
                $payload['is_assy_part'] = $component['is_assy_part'];
                unset($payload['component']);
                return $payload;
            })->values(),
        ]);
        $assyGroups = $choiceGroups->filter(fn ($group) => $group['choices']->contains(fn ($choice) => !empty($choice['choice_kind'])))->values();
        $plainChoiceGroups = $choiceGroups->reject(fn ($group) => $group['choices']->contains(fn ($choice) => !empty($choice['choice_kind'])));
        $assyGroupedComponentIds = $choiceGroups->flatMap(fn ($group) => $group['choices']->pluck('component_id'));
        $assemblyChoices = app(LogCardAssemblyIdentity::class)->assemblyChoicesByComponent($catalogGroups, $components, $workorder);
        $regularComponents = $components
            ->reject(fn (Component $component): bool => $assyGroupedComponentIds->contains((int) $component->id))
            ->values();

        $groups = $regularComponents
            ->filter(fn (Component $c) => $c->logCardUnitCount() === 1)
            ->groupBy(fn (Component $c) => $this->mobileLogCardGroupKey((string) $c->ipl_num))
            ->map(fn ($group, $key) => [
                'ipl_group' => (string) $key,
                'variants' => $group->sortBy('ipl_num')->map($componentPayload)->values()->all(),
            ])
            ->concat($plainChoiceGroups->map(function ($group) {
                $families = $group['choices']->map(fn ($choice) => $this->mobileLogCardGroupKey((string) $choice['ipl_num']))->unique();
                return ['ipl_group' => $families->count() === 1 ? $families->first() : $group['group_key'],
                    'variants' => $group['choices']->all()];
            }))
            ->values();

        $separate = collect();
        foreach ($regularComponents as $c) {
            $units = $c->logCardUnitCount();
            if ($units > 1) {
                for ($i = 1; $i <= $units; $i++) {
                    $separate->push(array_merge($componentPayload($c), [
                        'units_assy' => $units,
                        'unit_index' => $i,
                        'assembly_choices' => $assemblyChoices[(int) $c->id] ?? [],
                    ]));
                }
            }
        }

        if ($request->boolean('append_only')) {
            $stored = $this->decodeMobileLogCardRows(LogCard::where('workorder_id', $workorder->id)->first());
            $storedIds = collect($stored)->pluck('component_id')->filter()->map(fn ($id) => (int) $id);
            // A saved variant occupies its entire picker group, including excluded
            // rows. Quantity instances are independent and use their unit index.
            $assyGroups = $assyGroups->reject(fn ($group) => collect($group['choices'])
                ->contains(fn ($choice) => $storedIds->contains((int) $choice['component_id'])))->values();
            $groups = $groups->reject(fn ($group) => collect($group['variants'])
                ->contains(fn ($choice) => $storedIds->contains((int) $choice['component_id'])))->values();
            $separate = $separate->reject(fn ($choice) => collect($stored)->contains(fn ($row) =>
                (int) ($row['component_id'] ?? 0) === (int) $choice['component_id']
                && (int) ($row['unit_index'] ?? 0) === (int) $choice['unit_index']))->values();
        }

        return $this->ok([
            'exists' => $exists,
            'read_only' => (bool) ($access['read_only'] ?? false),
            'can_edit' => ! (bool) ($access['read_only'] ?? false),
            'read_only_message' => $access['message'] ?? null,
            'manual' => $manual ? $this->mobileLogCardManualPayload($manual) : null,
            'is_primary_manual' => $manualId === $primaryManualId,
            'available_manuals' => Manual::query()
                ->whereIn('id', $usedManualIds)
                ->orderBy('number')
                ->get(['id', 'number', 'title'])
                ->sortBy(fn (Manual $item): string => (string) $item->number, SORT_NATURAL | SORT_FLAG_CASE)
                ->map(fn (Manual $item) => $this->mobileLogCardManualPayload($item))
                ->values(),
            'assy_groups' => $assyGroups->values(),
            'groups' => $groups,
            'separate' => $separate->values(),
            'order_ranks' => $manual && app(\App\Services\ManualLogCardOrder::class)->followsManualOrder($workorder)
                ? app(\App\Services\ManualLogCardOrder::class)->ranks($manual) : [],
        ]);
    }

    public function logCardDraft(Request $request, int $workorderId): JsonResponse
    {
        $workorder = $this->findWorkorder($workorderId);
        $setting = \App\Models\UserUiSetting::query()
            ->where('user_id', $request->user()->id)->where('scope', 'mobile.log-card.draft')
            ->where('key', 'wo:'.$workorder->id)->first();

        return $this->ok(['draft' => $setting?->value]);
    }

    public function saveLogCardDraft(Request $request, int $workorderId): JsonResponse
    {
        $workorder = $this->findWorkorder($workorderId);
        $data = $request->validate([
            'value' => ['present', 'nullable', 'array'],
            'value.version' => [\Illuminate\Validation\Rule::requiredIf($request->input('value') !== null), 'integer', 'in:1'],
            'value.rows' => ['array', 'max:500'],
        ]);
        $data['value'] = $data['value'] ?? null;
        abort_if($data['value'] !== null && ! array_key_exists('rows', $data['value']), 422, 'Draft rows are required.');
        abort_if(strlen(json_encode($data['value'])) > 200000, 422, 'Draft is too large.');
        $key = ['user_id' => $request->user()->id, 'scope' => 'mobile.log-card.draft', 'key' => 'wo:'.$workorder->id];
        if ($data['value'] === null) {
            \App\Models\UserUiSetting::query()->where($key)->delete();
        } else {
            \App\Models\UserUiSetting::updateOrCreate($key, ['value' => $data['value']]);
        }

        return $this->ok(['draft' => $data['value']]);
    }

    public function logCardPhoto(Request $request, int $workorderId): JsonResponse
    {
        $workorder = $this->findWorkorder($workorderId);
        $access = app(LogCardTdrAccessService::class)->forWorkorder($workorder, $request->user());
        abort_if($access['read_only'] ?? false, 423, $access['message'] ?? 'Log Card editing is locked.');
        $data = $request->validate(['upload_id' => ['nullable', 'string', 'regex:/^[a-f0-9]{64}$/D']]);
        $uploadKey = empty($data['upload_id']) ? null : hash('sha256', 'log-card|'.$request->user()->id.'|'.($request->input('row_index') ?? '').'|'.$data['upload_id']);
        $response = app(\App\Http\Controllers\Mobile\MobileLogCardController::class)->storePhoto($request, $workorder, $uploadKey);
        $payload = $response->getData(true);
        // Native clients fetch media with bearer auth rather than a web session.
        $payload['photos'] = $this->mediaPayloads($workorder->getMedia('logs'));
        if (! empty($payload['photo']['id'])) {
            $payload['photo'] = $this->mediaPayload($workorder->getMedia('logs')->firstWhere('id', $payload['photo']['id']));
        }

        return $this->ok($payload);
    }

    /** Creates the card through the desktop store() so normalization and
     *  activity logging stay identical. */
    public function storeLogCard(Request $request, int $workorderId): JsonResponse
    {
        $workorder = $this->findWorkorder($workorderId, ['unit.manual']);
        abort_if(LogCard::query()->where('workorder_id', $workorder->id)->exists(), 422, 'Log Card for this workorder already exists.');

        return $this->persistMobileLogCard($request, $workorder, null);
    }

    /** Full replacement for API clients, or additive mobile picker update. */
    public function updateLogCard(Request $request, int $workorderId): JsonResponse
    {
        $workorder = $this->findWorkorder($workorderId, ['unit.manual']);
        return DB::transaction(function () use ($request, $workorder) {
            $logCard = LogCard::query()->where('workorder_id', $workorder->id)->lockForUpdate()->firstOrFail();

            return $this->persistMobileLogCard($request, $workorder, $logCard);
        });
    }

    public function updateLogCardRow(Request $request, LogCard $logCard, int $row): JsonResponse
    {
        $workorder = $this->findWorkorder((int) $logCard->workorder_id);
        $access = app(LogCardTdrAccessService::class)->forWorkorder($workorder, $request->user());
        abort_if(($access['read_only'] ?? false), 423, $access['message'] ?? 'Log Card editing is locked.');

        $data = $request->validate([
            'field' => ['required', 'in:included,serial_number,assy_serial_number,reason,new_serial_number'],
            'value' => ['nullable'],
        ]);

        return DB::transaction(function () use ($logCard, $row, $data) {
            $logCard = LogCard::query()->lockForUpdate()->findOrFail($logCard->id);
            $rows = $this->decodeMobileLogCardRows($logCard);
            abort_if(\App\Services\LogCardChildPositions::active($rows), 423, __('Use the desktop Log Card to edit child positions.'));
            abort_unless(
                isset($rows[$row])
                && is_array($rows[$row])
                && ($rows[$row]['row_type'] ?? '') !== 'manual'
                && ! empty($rows[$row]['component_id']),
                422,
                'Component row not found.'
            );

            $before = data_get($rows, $row.'.'.$data['field']);
            if ($data['field'] === 'included') {
                $booleanValue = filter_var($data['value'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                abort_if($booleanValue === null, 422, 'Included must be a boolean value.');
                $after = $booleanValue ? '1' : '0';
            } else {
                abort_unless(is_scalar($data['value']) || $data['value'] === null, 422, 'Value must be a string.');
                $after = trim((string) ($data['value'] ?? ''));
                abort_if(mb_strlen($after) > 255, 422, 'Value may not be greater than 255 characters.');
            }

            if ($before !== $after) {
                $rows[$row][$data['field']] = $after;
                $logCard->component_data = json_encode(array_values($rows), JSON_UNESCAPED_UNICODE);
                $logCard->save();
                $logCard->logActivityEvent(
                    'updated',
                    ['component_data.'.$row.'.'.$data['field'] => $before],
                    ['component_data.'.$row.'.'.$data['field'] => $after],
                    ['row' => $row, 'field' => $data['field'], 'source' => 'api.mobile.log_card_inline'],
                );
            }

            return $this->ok(['field' => $data['field'], 'value' => $after]);
        });
    }

    public function updateLogCardRowVariant(Request $request, LogCard $logCard, int $row): JsonResponse
    {
        $workorder = $this->findWorkorder((int) $logCard->workorder_id);
        $access = app(LogCardTdrAccessService::class)->forWorkorder($workorder, $request->user());
        abort_if(($access['read_only'] ?? false), 423, $access['message'] ?? 'Log Card editing is locked.');

        $data = $request->validate([
            'component_id' => ['required', 'integer', 'exists:components,id'],
        ]);

        return DB::transaction(function () use ($logCard, $row, $data, $workorder) {
            $logCard = LogCard::query()->lockForUpdate()->findOrFail($logCard->id);
            $rows = $this->decodeMobileLogCardRows($logCard);
            abort_if(\App\Services\LogCardChildPositions::active($rows), 423, __('Use the desktop Log Card to edit child positions.'));
            abort_unless(
                isset($rows[$row])
                && is_array($rows[$row])
                && ($rows[$row]['row_type'] ?? '') !== 'manual'
                && ! empty($rows[$row]['component_id']),
                422,
                'Component row not found.'
            );
            $current = Component::query()->find((int) ($rows[$row]['component_id'] ?? 0));
            $candidate = Component::query()->with('assemblies')->findOrFail((int) $data['component_id']);
            $iplGroup = (string) ($rows[$row]['ipl_group'] ?? '');

            // Same manual + same IPL suffix group only (desktop variant rule).
            abort_unless(
                $current
                && (int) $candidate->manual_id === (int) $current->manual_id
                && (bool) $candidate->log_card
                && $candidate->logCardUnitCount() === 1
                && $iplGroup !== ''
                && $this->mobileLogCardGroupKey((string) $candidate->ipl_num) === $iplGroup,
                422,
                'Component is not a variant of this row.'
            );

            $primaryManualId = (int) ($workorder->unit->manual_id ?? 0);
            if ((int) $candidate->manual_id === $primaryManualId && $workorder->unit) {
                abort_unless(
                    app(ManualIplBranchRuleResolver::class)
                        ->allowsComponentForUnit($workorder->unit, (string) $candidate->ipl_num, $primaryManualId),
                    422,
                    'This variant is not allowed for the unit of this workorder.'
                );
            }

            $before = (int) ($rows[$row]['component_id'] ?? 0);
            if ($before !== (int) $candidate->id) {
                $beforeRow = $rows[$row];
                $rows[$row]['component_id'] = (string) $candidate->id;
                $this->applyMobileLogCardAssembly($rows[$row], $candidate, $candidate->assemblies->first());
                $logCard->component_data = json_encode(array_values($rows), JSON_UNESCAPED_UNICODE);
                $logCard->save();
                $changes = LogCard::buildActivityChanges([
                    'component_data' => [[$beforeRow], [$rows[$row]]],
                ]);
                $logCard->logActivityEvent(
                    'updated',
                    $this->rebaseMobileLogCardActivityPaths($changes['old'], $row),
                    $this->rebaseMobileLogCardActivityPaths($changes['attributes'], $row),
                    ['row' => $row, 'field' => 'component_id', 'source' => 'api.mobile.log_card_variant'],
                );
            }

            return $this->ok([
                'component_id' => (int) $candidate->id,
                'component' => $this->mobileLogCardComponentPayload($candidate),
                'component_assembly_id' => (int) ($rows[$row]['component_assembly_id'] ?? 0) ?: null,
            ]);
        });
    }

    public function updateLogCardRowAssembly(Request $request, LogCard $logCard, int $row): JsonResponse
    {
        $workorder = $this->findWorkorder((int) $logCard->workorder_id);
        $access = app(LogCardTdrAccessService::class)->forWorkorder($workorder, $request->user());
        abort_if(($access['read_only'] ?? false), 423, $access['message'] ?? 'Log Card editing is locked.');

        $data = $request->validate([
            'component_assembly_id' => ['nullable', 'integer', 'exists:component_assemblies,id'],
            'assy_selection_explicit' => ['nullable', 'boolean'],
            'assy_option_id' => ['nullable', 'integer', 'min:1'],
        ]);

        return DB::transaction(function () use ($logCard, $row, $data, $workorder) {
            $logCard = LogCard::query()->lockForUpdate()->findOrFail($logCard->id);
            $rows = $this->decodeMobileLogCardRows($logCard);
            abort_if(\App\Services\LogCardChildPositions::active($rows), 423, __('Use the desktop Log Card to edit child positions.'));
            abort_unless(
                isset($rows[$row])
                && is_array($rows[$row])
                && ($rows[$row]['row_type'] ?? '') !== 'manual'
                && ! empty($rows[$row]['component_id']),
                422,
                'Component row not found.'
            );

            $component = Component::query()->with('assemblies')->findOrFail((int) $rows[$row]['component_id']);
            $assembly = $component->assemblies->first();
            if (! empty($data['component_assembly_id'])) {
                $assembly = $component->assemblies->firstWhere('id', (int) $data['component_assembly_id']);
                abort_unless($assembly, 422, 'Assembly does not belong to this component.');
            }

            $beforeRow = $rows[$row];
            if (! empty($data['assy_selection_explicit'])) {
                $choices = app(LogCardAssemblyIdentity::class)->assemblyChoicesByComponent(
                    ManualPartGroup::with('options.coverages')->where('manual_id', $component->manual_id)->get(),
                    collect([$component]), $workorder
                );
                $optionId = (int) ($data['assy_option_id'] ?? 0);
                $choice = collect($choices[(int) $component->id] ?? [])->firstWhere('option_id', $optionId);
                abort_if($optionId && ! $choice, 422, 'Assembly does not belong to this component.');
                $input = array_merge($rows[$row], [
                    'assy_selection_explicit' => '1', 'assy_option_id' => $optionId ?: null,
                    'manual_part_group_choice' => 'component', 'manual_part_group_id' => $choice['group_id'] ?? null,
                    'manual_part_group_option_id' => null, 'component_assembly_id' => null,
                ]);
                $rows[$row] = collect($this->buildMobileLogCardRows([$input], $workorder, $logCard))
                    ->first(fn ($value) => ! empty($value['component_id']));
            } else {
                $this->applyMobileLogCardAssembly($rows[$row], $component, $assembly);
            }
            if ($beforeRow !== $rows[$row]) {
                $logCard->component_data = json_encode(array_values($rows), JSON_UNESCAPED_UNICODE);
                $logCard->save();
                $changes = LogCard::buildActivityChanges([
                    'component_data' => [[$beforeRow], [$rows[$row]]],
                ]);
                $logCard->logActivityEvent(
                    'updated',
                    $this->rebaseMobileLogCardActivityPaths($changes['old'], $row),
                    $this->rebaseMobileLogCardActivityPaths($changes['attributes'], $row),
                    ['row' => $row, 'field' => 'component_assembly_id', 'source' => 'api.mobile.log_card_assembly'],
                );
            }

            return $this->ok([
                'component_assembly_id' => (int) ($rows[$row]['component_assembly_id'] ?? 0) ?: null,
                'assy_part_number' => (string) ($rows[$row]['assy_part_number'] ?? ''),
                'assy_ipl_num' => (string) ($rows[$row]['assy_ipl_num'] ?? ''),
                'units_assy' => (string) ($rows[$row]['units_assy'] ?? ''),
            ]);
        });
    }

    private function persistMobileLogCard(Request $request, Workorder $workorder, ?LogCard $logCard): JsonResponse
    {
        abort_if($this->usesDesktopLogCardPositions($workorder, $logCard), 423, __('Use the desktop Log Card to edit child positions.'));

        $access = app(LogCardTdrAccessService::class)->forWorkorder($workorder, $request->user());
        abort_if(($access['read_only'] ?? false), 423, $access['message'] ?? 'Log Card editing is locked.');

        $data = $request->validate([
            'append_only' => ['nullable', 'boolean'],
            'rows' => ['required', 'array', 'min:1', 'max:500'],
            'rows.*.component_id' => ['required', 'integer', 'exists:components,id'],
            'rows.*.manual_id' => ['nullable', 'integer', 'exists:manuals,id'],
            'rows.*.ipl_group' => ['nullable', 'string', 'max:50'],
            'rows.*.included' => ['nullable', 'boolean'],
            'rows.*.serial_number' => ['nullable'],
            'rows.*.assy_serial_number' => ['nullable'],
            'rows.*.reason' => ['nullable'],
            'rows.*.new_serial_number' => ['nullable'],
            'rows.*.component_assembly_id' => ['nullable', 'integer', 'exists:component_assemblies,id'],
            'rows.*.manual_part_group_id' => ['nullable', 'integer', 'exists:manual_part_groups,id'],
            'rows.*.manual_part_group_option_id' => ['nullable', 'integer', 'exists:manual_part_group_options,id'],
            'rows.*.manual_part_group_choice' => ['nullable', 'string', 'in:component,assy'],
            'rows.*.assy_selection_explicit' => ['nullable', 'boolean'],
            'rows.*.assy_option_id' => ['nullable', 'integer', 'min:1'],
            'rows.*.unit_index' => ['nullable', 'integer', 'min:1', 'max:999'],
            'rows.*.units_assy' => ['nullable', 'string', 'max:100'],
        ]);
        $rows = $this->buildMobileLogCardRows($data['rows'], $workorder, $logCard);
        if ($logCard && $request->boolean('append_only')) {
            $this->validateMobileLogCardAdditions($request, $workorder, $rows);
            $stored = json_decode((string) $logCard->component_data, true) ?: [];
            foreach (collect($rows)->where('row_type', '!=', 'manual')->groupBy('manual_id') as $manualId => $additions) {
                $lastIndex = null;
                foreach ($stored as $index => $row) {
                    if ((int) ($row['manual_id'] ?? 0) === (int) $manualId) $lastIndex = $index;
                }
                if ($lastIndex === null) {
                    $stored[] = collect($rows)->first(fn ($row) => ($row['row_type'] ?? '') === 'manual'
                        && (int) $row['manual_id'] === (int) $manualId);
                    array_push($stored, ...$additions->all());
                } else {
                    array_splice($stored, $lastIndex + 1, 0, $additions->all());
                }
            }
            $rows = $stored;
            abort_if(collect($rows)->where('row_type', '!=', 'manual')->count() > 500, 422,
                'Log Card may not contain more than 500 component rows.');
        }

        $inner = Request::create('', $logCard ? 'PUT' : 'POST', [
            'workorder_id' => $workorder->id,
            'component_data' => json_encode($rows, JSON_UNESCAPED_UNICODE),
        ]);
        $inner->headers->set('Accept', 'application/json');
        $inner->headers->set('X-Requested-With', 'XMLHttpRequest');
        $inner->setUserResolver(fn () => $request->user());

        $controller = app(LogCardController::class);
        $response = $logCard
            ? $controller->update($inner, $logCard->id)
            : $controller->store($inner);
        $payload = json_decode($response->getContent(), true) ?: [];
        if (! ($payload['success'] ?? false)) {
            return $this->fail(
                $payload['message'] ?? ($logCard ? 'Failed to update Log Card.' : 'Failed to create Log Card.'),
                $response->getStatusCode() >= 400 ? $response->getStatusCode() : 422,
                $payload['errors'] ?? []
            );
        }

        $saved = LogCard::query()->where('workorder_id', $workorder->id)->firstOrFail();

        return $this->ok([
            'log_card_id' => (int) $saved->id,
            'rows_count' => collect($rows)->where('row_type', '!=', 'manual')->count(),
        ], [], $logCard ? 'Log Card updated.' : 'Log Card created.');
    }

    /** Validate against a fresh picker while holding the saved card lock. */
    private function validateMobileLogCardAdditions(Request $request, Workorder $workorder, array $rows): void
    {
        foreach (collect($rows)->where('row_type', '!=', 'manual')->groupBy('manual_id') as $manualId => $additions) {
            $templateRequest = Request::create('', 'GET', ['manual_id' => $manualId, 'append_only' => true]);
            $templateRequest->setUserResolver(fn () => $request->user());
            $template = $this->logCardTemplate($templateRequest, $workorder->id)->getData(true)['data'];
            $slots = [];
            foreach (array_merge($template['assy_groups'], $template['groups']) as $index => $group) {
                foreach ($group['choices'] ?? $group['variants'] as $choice) {
                    $slots[$choice['component_id'].':0'] = 'group:'.$index;
                }
            }
            foreach ($template['separate'] as $choice) {
                $key = $choice['component_id'].':'.$choice['unit_index'];
                $slots[$key] = 'unit:'.$key;
            }
            $used = [];
            foreach ($additions as $row) {
                $slot = $slots[$row['component_id'].':'.(int) ($row['unit_index'] ?? 0)] ?? null;
                abort_if($slot === null || isset($used[$slot]), 422,
                    'A selected part is already in the Log Card or is no longer available. Cancel and reopen Update Log Card.');
                $used[$slot] = true;
            }
        }
    }

    /** @param list<array<string, mixed>> $inputRows */
    private function buildMobileLogCardRows(array $inputRows, Workorder $workorder, ?LogCard $logCard): array
    {
        $componentIds = collect($inputRows)->pluck('component_id')->map(fn ($id) => (int) $id)->unique()->values();
        $components = Component::query()
            ->with(['manual:id,number,title', 'assemblies'])
            ->whereIn('id', $componentIds)
            ->get()
            ->keyBy('id');
        $existingComponentIds = collect($this->decodeMobileLogCardRows($logCard))
            ->pluck('component_id')
            ->map(fn ($id) => (int) $id)
            ->filter()
            ->unique();
        $primaryManualId = (int) ($workorder->unit->manual_id ?? 0);
        $usedManualIds = $workorder->usedManualIds();
        $resolver = app(ManualIplBranchRuleResolver::class);
        $compositionGroups = ManualPartGroup::query()
            ->with(['options.coverages'])
            ->whereIn('manual_id', $usedManualIds)
            ->get();
        $submittedPartGroupIds = collect($inputRows)
            ->pluck('manual_part_group_id')
            ->map(fn ($id): int => (int) $id)
            ->filter()
            ->unique();
        $assyGroupsById = app(LogCardAssemblyIdentity::class)->groupsForWorkorder($compositionGroups, $workorder)
            ->whereIn('id', $submittedPartGroupIds)
            ->keyBy('id');
        $componentIdsByGroup = app(ManualPartGroupCompositionResolver::class)
            ->componentIdsByGroup($compositionGroups, $workorder);
        $canonicalRows = [];
        $explicitChoices = app(LogCardAssemblyIdentity::class)->assemblyChoicesByComponent($compositionGroups, $components, $workorder);
        $allAssyGroupsById = $compositionGroups->keyBy('id');

        foreach ($inputRows as $inputRow) {
            $component = $components->get((int) $inputRow['component_id']);
            abort_unless($component, 422, 'Component not found.');
            $isExistingComponent = $existingComponentIds->contains((int) $component->id);
            abort_unless((bool) $component->log_card || $isExistingComponent, 422, 'Component is not enabled for Log Card.');

            $manualId = (int) $component->manual_id;
            abort_unless(
                in_array($manualId, $usedManualIds, true) || $isExistingComponent,
                422,
                'Component manual is not used by this Workorder.'
            );
            abort_if(
                isset($inputRow['manual_id']) && (int) $inputRow['manual_id'] !== $manualId,
                422,
                'Component does not belong to the selected manual.'
            );
            if ($manualId === $primaryManualId && $workorder->unit && ! $isExistingComponent) {
                abort_unless(
                    $resolver->allowsComponentForUnit($workorder->unit, (string) $component->ipl_num, $primaryManualId),
                    422,
                    'Component is not allowed for the unit of this workorder.'
                );
            }

            $identity = app(LogCardAssemblyIdentity::class);
            if (! $logCard && (int) $component->units_assy > 1) {
                $unitIndex = (int) ($inputRow['unit_index'] ?? 0);
                abort_unless($unitIndex >= 1 && $unitIndex <= (int) $component->units_assy,
                    422, 'Select the individual unit for part '.$component->part_number.'.');
            }
            $choices = $explicitChoices[(int) $component->id] ?? [];
            abort_if(!$identity->isExplicitNoAssembly($inputRow) && $identity->needsAssemblyChoice($inputRow) && count($choices) > 1,
                422, 'Select an ASSY for part '.$component->part_number.'.');
            $inputRow = $identity->withAutomaticAssembly($inputRow, $choices);
            $partGroupId = (int) ($inputRow['manual_part_group_id'] ?? 0);
            $partGroupOptionId = (int) ($inputRow['manual_part_group_option_id'] ?? 0);
            $partGroupChoice = (string) ($inputRow['manual_part_group_choice'] ?? '');
            $explicit = app(LogCardAssemblyIdentity::class)->isExplicitSelection($inputRow);
            $noAssembly = app(LogCardAssemblyIdentity::class)->isExplicitNoAssembly($inputRow);
            $explicitChoice = app(LogCardAssemblyIdentity::class)->selectedAssemblyChoice($inputRow, $explicitChoices[(int) $component->id] ?? []);
            abort_if($explicit && ! $noAssembly && ($partGroupChoice !== 'component'
                || ! $explicitChoice),
                422, 'Invalid explicit ASSY selection for this component.');
            abort_if(! $explicit && (int) ($inputRow['assy_option_id'] ?? 0) > 0, 422, 'ASSY selection must be explicit.');
            $partGroup = ($explicit ? $allAssyGroupsById : $assyGroupsById)->get($partGroupId);
            $partGroupOption = $explicit
                ? $partGroup?->options->firstWhere('id', $explicitChoice['option_id'] ?? 0)
                : ($partGroupChoice === 'component'
                    ? $partGroup?->options->firstWhere('id', $explicitChoice['option_id'] ?? 0)
                    : $partGroup?->options->first());
            if ($partGroupId > 0 || $partGroupOptionId > 0) {
                abort_unless(
                    $partGroup
                    && $partGroupOption
                    && $partGroup->type === ManualPartGroup::TYPE_ASSY
                    && (int) $partGroup->manual_id === $manualId
                    && in_array($partGroupChoice, ['component', 'assy'], true),
                    422,
                    'Invalid ASSY group selection for this Log Card.'
                );
                $memberIds = collect($componentIdsByGroup[$partGroupId] ?? []);
                abort_unless($memberIds->contains((int) $component->id), 422, 'Component does not belong to this ASSY group.');
                abort_unless(
                    $partGroupChoice === 'assy'
                        ? $partGroupOptionId === (int) $partGroupOption->id
                            && (int) ($partGroupOption->component_id ?? 0) === (int) $component->id
                        : $partGroupOptionId === 0,
                    422,
                    'Invalid ASSY option selection for this Log Card.'
                );
            }

            $unitIndex = (int) ($inputRow['unit_index'] ?? 0);
            $row = [
                'component_id' => (string) $component->id,
                'included' => (! array_key_exists('included', $inputRow) || (bool) $inputRow['included']) ? '1' : '0',
                'serial_number' => $this->mobileLogCardText($inputRow['serial_number'] ?? null),
                'assy_serial_number' => $this->mobileLogCardText($inputRow['assy_serial_number'] ?? null),
                'reason' => $this->mobileLogCardText($inputRow['reason'] ?? null),
                'new_serial_number' => $this->mobileLogCardText($inputRow['new_serial_number'] ?? null),
                'manual_id' => (string) $manualId,
                'assy_selection_explicit' => ($explicit || ($partGroupChoice === 'component' && $partGroupOption)) ? '1' : '0',
                'assy_option_id' => ! $noAssembly && ($explicit || ($partGroupChoice === 'component' && $partGroupOption)) ? (string) $partGroupOption->id : null,
            ];
            if ($unitIndex > 0) {
                $row['unit_index'] = (string) $unitIndex;
                $row['units_assy'] = (string) ($inputRow['units_assy'] ?? $component->units_assy ?? '');
            } else {
                $row['ipl_group'] = (string) ($inputRow['ipl_group'] ?? $this->mobileLogCardGroupKey((string) $component->ipl_num));
            }

            if ($noAssembly) {
                $row = app(LogCardAssemblyIdentity::class)->withoutAssembly($row);
                $row['part_number'] = (string) $component->part_number;
                $row['name'] = (string) $component->name;
            } elseif ($partGroupId > 0) {
                $row['manual_part_group_id'] = (string) $partGroupId;
                $row['manual_part_group_choice'] = $partGroupChoice;
                $row['part_number'] = (string) ($component->part_number ?? '');
                $row['name'] = (string) ($component->name ?? '');
                $row['component_assembly_id'] = '';
                if ($partGroupChoice === 'assy') {
                    $row['manual_part_group_option_id'] = (string) $partGroupOption->id;
                    $isActualAssyPart = (int) ($partGroupOption->component_id ?? 0) === (int) $component->id
                        && strcasecmp(
                            trim((string) ($partGroupOption->part_number ?? '')),
                            trim((string) ($component->part_number ?? ''))
                        ) === 0;
                    $row['assy_part_number'] = $isActualAssyPart ? '' : (string) ($partGroupOption->part_number ?? '');
                    $row['assy_ipl_num'] = $isActualAssyPart ? '' : (string) ($partGroupOption->ipl_num ?? '');
                } else {
                    $isActualAssyPart = (int) ($partGroupOption->component_id ?? 0) === (int) $component->id;
                    $row['assy_part_number'] = $isActualAssyPart ? '' : (string) ($partGroupOption->part_number ?? '');
                    $row['assy_ipl_num'] = $isActualAssyPart ? '' : (string) ($partGroupOption->ipl_num ?? '');
                }
            } else {
                $assembly = $component->assemblies->first();
                if (! empty($inputRow['component_assembly_id'])) {
                    $assembly = $component->assemblies->firstWhere('id', (int) $inputRow['component_assembly_id']);
                    abort_unless($assembly, 422, 'Assembly does not belong to this component.');
                }
                if ($assembly) {
                    $this->applyMobileLogCardAssembly($row, $component, $assembly);
                }
            }

            $canonicalRows[] = $row;
        }

        $groupedByManual = [];
        $manualOrder = [];
        foreach ($canonicalRows as $row) {
            $manualId = (int) $row['manual_id'];
            if (! array_key_exists($manualId, $groupedByManual)) {
                $groupedByManual[$manualId] = [];
                $manualOrder[] = $manualId;
            }
            $groupedByManual[$manualId][] = $row;
        }

        $rows = [];
        foreach ($manualOrder as $manualId) {
            $manual = $components->first(fn (Component $component) => (int) $component->manual_id === $manualId)?->manual;
            $rows[] = [
                'row_type' => 'manual',
                'manual_id' => (string) $manualId,
                'manual_label' => (string) ($manual?->number ?? ''),
            ];
            array_push($rows, ...$groupedByManual[$manualId]);
        }

        return $rows;
    }

    private function mobileLogCardText(mixed $value): string
    {
        abort_unless(is_scalar($value) || $value === null, 422, 'Log Card field values must be scalar.');
        $value = trim((string) ($value ?? ''));
        abort_if(mb_strlen($value) > 255, 422, 'Log Card field value may not be greater than 255 characters.');

        return $value;
    }

    /** @return array{0: Collection, 1: Collection} */
    private function mobileLogCardAssyGroups(int $manualId, Collection $components, callable $componentPayload, Workorder $workorder): array
    {
        $componentsById = $components->keyBy(fn (Component $component): int => (int) $component->id);
        $assignedComponentIds = collect();

        $allGroups = ManualPartGroup::query()
            ->where('manual_id', $manualId)
            ->with(['options.coverages', 'options.component'])
            ->orderBy('id')
            ->get();
        $componentIdsByGroup = app(ManualPartGroupCompositionResolver::class)
            ->componentIdsByGroup($allGroups, $workorder);

        $assemblyChoices = app(LogCardAssemblyIdentity::class)->assemblyChoicesByComponent($allGroups, $components, $workorder);
        $groups = app(LogCardAssemblyIdentity::class)->groupsForWorkorder($allGroups, $workorder)
            ->where('type', ManualPartGroup::TYPE_ASSY)
            ->map(function (ManualPartGroup $group) use (
                $componentsById,
                $assignedComponentIds,
                $componentPayload,
                $componentIdsByGroup,
                $assemblyChoices
            ): ?array {
                $option = $group->options->first();
                if (! $option) {
                    return null;
                }

                $memberIds = collect($componentIdsByGroup[(int) $group->id] ?? [])
                    ->map(fn ($id): int => (int) $id)
                    ->filter(fn (int $id): bool => $id > 0
                        && $componentsById->has($id)
                        && $componentsById->get($id)->logCardUnitCount() === 1
                        && ($id === (int) $option->component_id
                            || collect($assemblyChoices[$id] ?? [])->contains('group_id', (int) $group->id))
                        && ! $assignedComponentIds->contains($id))
                    ->unique()
                    ->values();
                $assyComponentId = (int) ($option->component_id ?? 0);
                $assyPartNumber = trim((string) ($option->part_number ?? ''));
                $assyIplNumber = trim((string) ($option->ipl_num ?? ''));
                $choices = $memberIds->map(function (int $componentId) use (
                    $componentsById,
                    $componentPayload,
                    $group,
                    $option,
                    $assyComponentId,
                    $assyPartNumber,
                    $assyIplNumber,
                    $assemblyChoices
                ): array {
                    $component = $componentsById->get($componentId);
                    $isAssyPart = $componentId === $assyComponentId;
                    $ownChoice = collect($assemblyChoices[$componentId] ?? [])
                        ->firstWhere('group_id', (int) $group->id);

                    return array_merge($componentPayload($component), [
                        'choice_kind' => $isAssyPart ? 'assy' : 'component',
                        'manual_part_group_id' => (int) $group->id,
                        'manual_part_group_option_id' => $isAssyPart ? (int) $option->id : null,
                        'assy_part_number' => $isAssyPart ? '' : ($ownChoice['part_number'] ?? $assyPartNumber),
                        'assy_ipl_num' => $isAssyPart ? '' : ($ownChoice['ipl_num'] ?? $assyIplNumber),
                        'is_assy_part' => $isAssyPart,
                        'assembly_choices' => $isAssyPart ? [] : ($assemblyChoices[$componentId] ?? []),
                    ]);
                })->values();

                if ($choices->isEmpty()) {
                    return null;
                }

                $memberIds->each(fn (int $componentId) => $assignedComponentIds->push($componentId));

                return [
                    'group_id' => (int) $group->id,
                    'group_key' => 'assy_group_'.$group->id,
                    'name' => (string) $group->name,
                    'type' => ManualPartGroup::TYPE_ASSY,
                    'selection_type' => 'radio',
                    'choices' => $choices->all(),
                ];
            })
            ->filter()
            ->values();

        $groups = $groups->flatMap(function (array $row) {
            return collect($row['choices'])->groupBy(fn ($choice) => app(LogCardAssemblyIdentity::class)->logCardFamilyKey($choice))
                ->map(fn ($choices, $family) => array_merge($row, [
                    'group_key' => $row['group_key'].'_family_'.$family,
                    'choices' => $choices->values()->all(),
                ]))->values();
        })->values();

        return [$groups, $assignedComponentIds->unique()->values()];
    }

    private function mobileLogCardComponentPayload(Component $component): array
    {
        return [
            'id' => (int) $component->id,
            'component_id' => (int) $component->id,
            'manual_id' => (int) $component->manual_id,
            'name' => (string) $component->name,
            'part_number' => (string) $component->part_number,
            'ipl_num' => (string) $component->ipl_num,
            'units_assy' => (string) ($component->units_assy ?? ''),
            'assemblies' => $component->relationLoaded('assemblies')
                ? $component->assemblies->map(fn (ComponentAssembly $assembly) => [
                    'id' => (int) $assembly->id,
                    'assy_part_number' => (string) ($assembly->assy_part_number ?? ''),
                    'assy_ipl_num' => (string) ($assembly->assy_ipl_num ?? ''),
                    'units_assy' => (string) ($assembly->units_assy ?? ''),
                ])->values()->all()
                : [],
        ];
    }

    private function mobileLogCardManualPayload(Manual $manual): array
    {
        return [
            'id' => (int) $manual->id,
            'number' => (string) $manual->number,
            'title' => (string) ($manual->title ?? ''),
            'label' => trim((string) $manual->number . ' ' . (string) ($manual->title ?? '')),
        ];
    }

    private function applyMobileLogCardAssembly(array &$row, Component $component, ?ComponentAssembly $assembly): void
    {
        unset($row['component_assembly_id'], $row['assy_part_number'], $row['assy_ipl_num']);
        if ($assembly) {
            $row['component_assembly_id'] = (string) $assembly->id;
            $row['assy_part_number'] = (string) ($assembly->assy_part_number ?? '');
            $row['assy_ipl_num'] = (string) ($assembly->assy_ipl_num ?? '');
            $row['units_assy'] = (string) ($assembly->units_assy ?? ($row['units_assy'] ?? ''));

            return;
        }

        if (trim((string) ($component->assy_part_number ?? '')) !== '') {
            $row['assy_part_number'] = trim((string) $component->assy_part_number);
        }
        if (trim((string) ($component->assy_ipl_num ?? '')) !== '') {
            $row['assy_ipl_num'] = trim((string) $component->assy_ipl_num);
        }
    }

    private function rebaseMobileLogCardActivityPaths(array $values, int $row): array
    {
        $rebased = [];
        foreach ($values as $path => $value) {
            $rebased[preg_replace('/^component_data\.0(?=\.|$)/', 'component_data.' . $row, (string) $path)] = $value;
        }

        return $rebased;
    }

    protected function decodeMobileLogCardRows(?LogCard $logCard): array
    {
        if (! $logCard || ! $logCard->component_data) {
            return [];
        }
        $rows = is_array($logCard->component_data)
            ? $logCard->component_data
            : json_decode((string) $logCard->component_data, true);

        return is_array($rows)
            ? app(LogCardAssemblyIdentity::class)->cleanRows(array_values($rows), $logCard->workorder)
            : [];
    }

    private function usesDesktopLogCardPositions(Workorder $workorder, ?LogCard $logCard): bool
    {
        if (! $logCard) {
            return app(\App\Services\LogCardChildPositions::class)->configuration($workorder) !== null;
        }

        return \App\Services\LogCardChildPositions::active($this->decodeMobileLogCardRows($logCard));
    }

    /** Desktop grouping rule: base "FIG-ITEM" prefix of the ipl number. */
    protected function mobileLogCardGroupKey(string $iplNum): string
    {
        return preg_match('/^(\d+-\d+)/', $iplNum, $m) ? $m[1] : $iplNum;
    }

    /** FCM device token — stored on the session row (dies with logout). */
    public function storePushToken(Request $request): JsonResponse
    {
        $data = $request->validate([
            'fcm_token' => ['required', 'string', 'max:512'],
        ]);

        $request->attributes->get('mobile_api_token')?->update(['fcm_token' => $data['fcm_token']]);

        return $this->ok(null, [], 'Push token stored.');
    }

    public function me(Request $request): JsonResponse
    {
        return $this->ok([
            'user' => $this->userPayload($request->user()->loadMissing(['role', 'team'])),
        ]);
    }

    public function bootstrap(Request $request): JsonResponse
    {
        $user = $request->user()->loadMissing(['role', 'team']);

        return $this->ok([
            'user' => $this->userPayload($user),
            'menu_mode' => $user->roleIs('Paint') ? 'paint' : ($user->roleIs('Machining') ? 'machining' : 'workorders'),
            'available_menu_modes' => $this->availableMenuModes($user),
            'media_groups' => $this->mediaGroups(),
            'date_format' => 'YYYY-MM-DD',
            'display_date_format' => 'dd/mmm/yyyy',
            'offline_mode' => false,
            'photo_upload' => [
                'compress_on_client' => false,
                'queue_on_client' => true,
                'delete_local_after_success' => true,
                'landscape_only' => true,
                'required_orientation' => 'landscape',
                'orientation_message' => MobileLandscapePhotoProcessor::VALIDATION_MESSAGE,
            ],
            'navigation' => $this->navigationPayload($user),
            'screens' => $this->screenCatalogPayload($user),
        ]);
    }

    public function profile(Request $request): JsonResponse
    {
        $user = $request->user()->loadMissing(['role', 'team', 'media']);

        return $this->ok([
            'profile' => $this->profilePayload($user),
            'teams' => Team::query()
                ->when(!$user->canChangeOwnTeam(), fn ($query) => $query->whereKey($user->team_id))
                ->orderBy('name')
                ->get(['id', 'name'])
                ->map(fn (Team $team) => $this->teamPayload($team))
                ->values(),
        ]);
    }

    public function updateProfile(UpdateProfileRequest $request): JsonResponse
    {
        $data = $request->validated();

        $user = $request->user();
        $user->update([
            'name' => $data['name'],
            'phone' => $this->removeSpaces($data['phone'] ?? null),
            'birthday' => $this->parseProfileBirthday($data['birthday'] ?? null),
            'stamp' => $data['stamp'],
            ...($user->canChangeOwnTeam() ? ['team_id' => $data['team_id']] : []),
        ]);

        if ($request->hasFile('file')) {
            $user->clearMediaCollection('avatar');
            $user->addMedia($request->file('file'))->toMediaCollection('avatar');
        }

        $user->loadMissing(['role', 'team', 'media']);

        return $this->ok([
            'profile' => $this->profilePayload($user->fresh(['role', 'team', 'media'])),
        ], [], 'Changes saved.');
    }

    public function updatePassword(\App\Http\Requests\ChangePasswordRequest $request, UserPasswordService $passwords): JsonResponse
    {
        $passwords->changeUsingCurrentPassword(
            $request->user(),
            (string) $request->validated('old_pass'),
            (string) $request->validated('password')
        );

        return $this->ok(null, [
            'reauthentication_required' => true,
        ], 'Password changed. Sign in again with your new password.');
    }

    public function workorders(Request $request, WorkorderVisibilityService $visibility): JsonResponse
    {
        $user = $request->user();
        $scope = (string) $request->query('scope', 'my');
        $search = trim((string) $request->query('search', ''));
        $onlyDone = $scope === 'done' || $request->boolean('only_done');
        $includeDone = $onlyDone || $request->boolean('include_done');

        $query = Workorder::withDrafts()
            ->with(['unit.manual', 'customer', 'instruction', 'user'])
            ->orderByDesc('number');

        $this->reviewAccess()->applyWorkorderScope($query, $user);

        if ($scope === 'draft') {
            abort_unless($user->roleIs(['Shipping', 'Manager', 'Admin']), 403);
            $query->where('is_draft', true);
        } else {
            $query->where('is_draft', false);
            if ($includeDone) {
                $visibility->addListCompletion($query, $user);
            } else {
                $visibility->applyActiveFilterForUser($query, $user);
            }
            if ($scope !== 'all' && $scope !== 'done') {
                $query->where('user_id', $user->id);
            }
        }

        if ($search !== '') {
            $query->where('number', 'like', '%' . $search . '%');
        }

        $items = $query->get()
            ->filter(fn (Workorder $wo) => $scope === 'draft' || !$onlyDone || $wo->isDoneInList())
            ->map(fn (Workorder $wo) => $this->workorderListPayload($wo, $user))
            ->values();

        return $this->ok(['items' => $items]);
    }

    public function workorder(Request $request, int $workorderId): JsonResponse
    {
        $workorder = $this->findWorkorder($workorderId, [
            'unit.manual',
            'customer',
            'instruction',
            'user',
            'media',
        ]);

        return $this->ok([
            'workorder' => $this->workorderDetailPayload($workorder, $request->user()),
        ]);
    }

    public function updateStorage(Request $request, int $workorderId): JsonResponse
    {
        abort_unless($request->user()?->roleIs(['Shipping', 'Manager', 'Admin']), 403);

        $workorder = $this->findWorkorder($workorderId);
        $data = $request->validate([
            'storage_rack' => ['nullable', 'integer', 'min:0', 'max:999'],
            'storage_level' => ['nullable', 'integer', 'min:0', 'max:999'],
            'storage_column' => ['nullable', 'integer', 'min:0', 'max:999'],
        ]);

        $workorder->update($data);

        return $this->ok([
            'storage' => [
                'rack' => $workorder->storage_rack,
                'level' => $workorder->storage_level,
                'column' => $workorder->storage_column,
                'location' => $workorder->storage_location,
            ],
        ]);
    }

    public function updateArrivalBox(Request $request, int $workorderId): JsonResponse
    {
        abort_unless($request->user()?->roleIs(['Shipping', 'Manager', 'Admin']), 403);

        $workorder = $this->findWorkorder($workorderId);
        $data = $request->validate([
            'arrival_box_status' => ['nullable', 'in:ok,easy,medium,hard,replace'],
            'arrival_box_notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $status = $data['arrival_box_status'] ?? null;
        $notes = trim((string) ($data['arrival_box_notes'] ?? '')) ?: null;
        $hasArrivalBoxData = ! empty($status) || $notes !== null;

        $workorder->update([
            'arrival_box_status' => $status ?: null,
            'arrival_box_notes' => $notes,
            'arrival_box_recorded_by' => $hasArrivalBoxData ? $request->user()->id : null,
            'arrival_box_recorded_at' => $hasArrivalBoxData ? now() : null,
        ]);

        return $this->ok([
            'arrival_box' => $this->arrivalBoxPayload($workorder, $request->user()),
        ]);
    }

    public function workorderMedia(Request $request, int $workorderId): JsonResponse
    {
        $workorder = $this->findWorkorder($workorderId, ['media']);
        $category = (string) $request->query('category', 'photos');

        return $this->ok([
            'media' => $this->mediaPayloads($workorder->getMedia($category)),
        ]);
    }

    public function storeWorkorderMedia(Request $request, int $workorderId): JsonResponse
    {
        $workorder = $this->findWorkorder($workorderId);
        $data = $request->validate([
            'category' => ['nullable', 'string', 'max:100'],
            'label' => ['nullable', 'string', 'max:40'],
            'photos' => ['required', 'array', 'min:1'],
            'photos.*' => ['file', 'image', 'max:102400'],
            'upload_id' => ['nullable', 'string', 'regex:/^[a-f0-9]{64}$/D'],
        ]);

        $category = $data['category'] ?? 'photos';
        $uploadKey = empty($data['upload_id']) ? null : hash('sha256', 'workorder|'.$request->user()->id.'|'.$data['upload_id']);
        abort_if($uploadKey !== null && count($data['photos']) !== 1, 422, 'A retry must contain one photo.');
        $processor = app(MobileLandscapePhotoProcessor::class);
        $originals = $request->file('photos', []);
        $photos = $processor->prepareMany($originals, 'photos');
        foreach ($photos as $index => $photo) {
            try {
                app(WorkorderPhotoStorageService::class)->store($workorder, $photo, $category, [], $uploadKey);
            } finally {
                $processor->discardTemporaryFile($originals[$index], $photo);
            }
        }

        $workorder->load('media');

        return $this->ok([
            'media' => $this->mediaPayloads($workorder->getMedia($category)),
            'photo_count' => $workorder->getMedia($category)->count(),
        ]);
    }

    public function deleteWorkorderMedia(int $workorderId, Media $media): JsonResponse
    {
        abort_if(EcDocumentLibrary::isEc($media), 403);
        $workorder = $this->findWorkorder($workorderId);
        abort_unless(
            (int) $media->model_id === (int) $workorder->id
            && $media->model_type === $workorder->getMorphClass(),
            404
        );

        $media->delete();

        return $this->ok(['id' => $media->id]);
    }

    public function draftOptions(Request $request): JsonResponse
    {
        abort_unless($request->user()?->roleIs(['Shipping', 'Manager', 'Admin']), 403);
        $this->forbidReviewGlobalChanges($request);

        return $this->ok([
            'draft_number' => Workorder::nextDraftNumber(),
            'units' => Unit::query()
                ->with('manual:id,number,lib')
                ->orderBy('part_number')
                ->get()
                ->map(fn (Unit $unit) => $this->unitPayload($unit))
                ->values(),
            'customers' => Customer::query()
                ->orderBy('name')
                ->get(['id', 'name'])
                ->map(fn (Customer $customer) => [
                    'id' => $customer->id,
                    'name' => $customer->name,
                ])
                ->values(),
        ]);
    }

    public function storeDraft(Request $request): JsonResponse
    {
        abort_unless($request->user()?->roleIs(['Shipping', 'Manager', 'Admin']), 403);
        $this->forbidReviewGlobalChanges($request);

        $data = $request->validate([
            'unit_id' => ['required', 'integer', 'exists:units,id'],
            'customer_id' => ['required', 'integer', 'exists:customers,id'],
            'serial_number' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:255'],
            'open_at' => ['nullable', 'string'],
            'customer_po' => ['nullable', 'string', 'max:255'],
            'external_damage' => ['nullable', 'boolean'],
            'received_disassembly' => ['nullable', 'boolean'],
            'disassembly_upon_arrival' => ['nullable', 'boolean'],
            'nameplate_missing' => ['nullable', 'boolean'],
            'extra_parts' => ['nullable', 'boolean'],
            'storage_rack' => ['nullable', 'integer', 'min:0', 'max:999'],
            'storage_level' => ['nullable', 'integer', 'min:0', 'max:999'],
            'storage_column' => ['nullable', 'integer', 'min:0', 'max:999'],
            'arrival_box_status' => ['nullable', 'in:ok,easy,medium,hard,replace'],
            'arrival_box_notes' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $data['open_at'] = parse_project_date($request->input('open_at'));
        } catch (\InvalidArgumentException $e) {
            throw ValidationException::withMessages(['open_at' => $e->getMessage()]);
        }

        foreach (['external_damage', 'received_disassembly', 'disassembly_upon_arrival', 'nameplate_missing', 'extra_parts'] as $key) {
            $data[$key] = $request->boolean($key);
        }

        $data['user_id'] = $request->user()->id;
        $data['instruction_id'] = Instruction::query()->firstOrCreate(['name' => 'Draft'])->id;
        $data['arrival_box_notes'] = trim((string) ($data['arrival_box_notes'] ?? '')) ?: null;

        if (! empty($data['arrival_box_status']) || $data['arrival_box_notes'] !== null) {
            $data['arrival_box_recorded_by'] = $request->user()->id;
            $data['arrival_box_recorded_at'] = now();
        }

        $unit = Unit::query()->find($data['unit_id']);
        $submittedUnitName = trim((string) ($data['description'] ?? ''));
        $existingUnitName = trim((string) ($unit?->name ?? ''));
        $description = $submittedUnitName !== '' ? $submittedUnitName : $existingUnitName;
        $data['description'] = $description !== '' ? $description : null;

        $workorder = Workorder::createDraft($data);
        app(WorkorderNotifyService::class)->draftCreated(
            $workorder,
            (int) $request->user()->id,
            (string) $request->user()->selection_name
        );

        $workorder->load(['unit.manual', 'customer', 'instruction', 'user', 'media']);

        return $this->ok(['workorder' => $this->workorderDetailPayload($workorder, $request->user())], [], 'Draft created.', 201);
    }

    public function storeDraftUnit(Request $request): JsonResponse
    {
        abort_unless($request->user()?->roleIs(['Shipping', 'Manager', 'Admin']), 403);
        $this->forbidReviewGlobalChanges($request);

        $data = $request->validate([
            'part_number' => ['required', 'string', 'max:255'],
            'name' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:255'],
        ]);

        $unit = Unit::query()
            ->whereNull('manual_id')
            ->where('part_number', trim($data['part_number']))
            ->first();

        if (! $unit) {
            $unit = Unit::query()->create([
                'part_number' => trim($data['part_number']),
                'manual_id' => null,
                'verified' => true,
                'name' => $data['name'] ?? null,
                'description' => $data['description'] ?? null,
            ]);
        }

        return $this->ok(['unit' => $this->unitPayload($unit)], [], null, $unit->wasRecentlyCreated ? 201 : 200);
    }

    public function tasks(Request $request, int $workorderId): JsonResponse
    {
        $workorder = $this->findWorkorder($workorderId);
        $generalTasks = $this->mobileVisibleGeneralTasks($request->user());
        $allTasks = Task::active()
            ->whereIn('general_task_id', $generalTasks->pluck('id'))
            ->inDisplayOrder()
            ->get()
            ->groupBy('general_task_id');
        $tasks = $allTasks->map(fn ($group) => $this->mobileVisibleTasks($group, $request->user()));
        $mains = Main::query()
            ->with(['user:id,name,selection_name_order', 'task'])
            ->where('workorder_id', $workorder->id)
            ->get()
            ->keyBy('task_id');
        $gtDoneMap = $allTasks->map(fn ($group) => GeneralTask::tasksFinished($group, $mains));

        return $this->ok([
            'workorder' => $this->workorderMiniPayload($workorder),
            'groups' => $generalTasks->map(function (GeneralTask $group) use ($tasks, $mains, $gtDoneMap, $request) {
                return [
                    'id' => $group->id,
                    'name' => $group->name,
                    'is_done' => (bool) ($gtDoneMap[$group->id] ?? false),
                    'tasks' => ($tasks[$group->id] ?? collect())->map(function (Task $task) use ($mains, $request) {
                        $main = $mains[$task->id] ?? null;
                        $permissions = $this->taskDatePermissions($request->user(), $task);

                        return [
                            'id' => $task->id,
                            'name' => $task->name,
                            'has_start_date' => (bool) $task->task_has_start_date,
                            'restricted_finish' => $permissions['restricted_finish'],
                            'restriction_code' => $permissions['restriction_code'],
                            'can_edit_start' => $permissions['can_edit_start'],
                            'can_edit_finish' => $permissions['can_edit_finish'],
                            // Keep a stable object even before the first edit:
                            // iOS must receive main.ignore_row as an explicit boolean.
                            'main' => $main ? $this->mainPayload($main) : $this->emptyMainPayload($task),
                        ];
                    })->values(),
                ];
            })->values(),
        ]);
    }

    public function updateTaskDates(Request $request, int $workorderId, Task $task): JsonResponse
    {
        $workorder = $this->findWorkorder($workorderId);
        abort_if($task->archived_at !== null, 409, 'This task is archived.');
        $data = $request->validate([
            'date_start' => ['nullable', 'date'],
            'date_finish' => ['nullable', 'date'],
            'ignore_row' => ['nullable', 'boolean'],
        ]);

        $permissions = $this->taskDatePermissions($request->user(), $task);
        if (($request->exists('date_start') && ! $permissions['can_edit_start'])
            || ($request->exists('date_finish') && ! $permissions['can_edit_finish'])
            || ($request->exists('ignore_row') && ! $permissions['can_edit_dates'])) {
            abort(403);
        }

        $main = Main::query()
            ->where('workorder_id', $workorder->id)
            ->where('task_id', $task->id)
            ->when($task->workflowName() === Task::FINAL_INSPECTION, fn ($query) => $query->latest('id'))
            ->first();

        $beforeStart = optional($main?->date_start)->format('Y-m-d');
        $beforeFinish = optional($main?->date_finish)->format('Y-m-d');

        app(\App\Services\Workorders\SubmissionTrainingGuard::class)->check(
            $request->user(), $workorder, $task, $data
        );

        $ignoreRow = $request->exists('ignore_row')
            ? $request->boolean('ignore_row')
            : (bool) ($main?->ignore_row ?? false);
        $resolved = Main::validateAndResolveDates(
            $data,
            $task,
            $main,
            $ignoreRow,
            $request->exists('date_start'),
            $request->exists('date_finish')
        );

        if (! $main) {
            $main = new Main();
            $main->workorder_id = $workorder->id;
            $main->task_id = $task->id;
            $main->general_task_id = $task->general_task_id;
        }

        $dateWasChanged = ($request->exists('date_start')
                && $beforeStart !== optional($resolved['date_start'])->format('Y-m-d'))
            || ($request->exists('date_finish')
                && $beforeFinish !== optional($resolved['date_finish'])->format('Y-m-d'));

        if ($dateWasChanged) {
            $main->user_id = $request->user()->id;
        }

        $main->date_start = $resolved['date_start'];
        $main->date_finish = $resolved['date_finish'];
        $main->ignore_row = $ignoreRow;
        $main = app(FinalInspectionCompletion::class)->saveTask(
            $main, $task, $request->user(), $request->exists('date_finish')
        );

        $main->load(['user:id,name,selection_name_order', 'task']);

        return $this->ok(['main' => $this->mainPayload($main)]);
    }

    public function components(int $workorderId): JsonResponse
    {
        $workorder = $this->findWorkorder($workorderId, [
            'unit.manual',
            'tdrs.codes',
            'tdrs.necessaries',
            'tdrs.component.media',
        ]);
        $manualId = $workorder->unit?->manual_id;
        $tdrsByComponent = $workorder->tdrs
            ->filter(static fn (Tdr $tdr) => (bool) $tdr->component)
            ->groupBy('component_id');

        $attachedComponents = $tdrsByComponent
            ->map(function ($group) {
                $component = $group->first()->component;

                return $this->componentPayload($component, $group);
            })
            ->values();

        return $this->ok([
            'workorder' => $this->workorderMiniPayload($workorder),
            // attached_components is the native contract. Keep components as
            // a compatibility alias for older Android/iOS builds.
            'attached_components' => $attachedComponents,
            'components' => $attachedComponents,
            'manual_components' => $manualId
                ? app(\App\Services\WorkorderPartScopeResolver::class)->filterComponents(Component::query()
                    ->where('manual_id', $manualId)
                    ->with('media')
                    ->orderBy('ipl_num')
                    ->orderBy('part_number')
                    ->orderBy('name')
                    ->get(), $workorder)
                    ->map(fn (Component $component) => $this->componentPayload($component))
                    ->values()
                : [],
            'codes' => Code::query()->orderBy('name')->get(['id', 'name'])->values(),
            'necessaries' => Necessary::query()->orderBy('name')->get(['id', 'name'])->values(),
            'conditions' => Condition::active()->where('unit', false)->orderBy('name')->get(['id', 'name'])->values(),
            'can_create_tdr' => $this->canWriteTdrs($workorder, request()->user()),
            'can_update_tdr' => $this->canWriteTdrs($workorder, request()->user()),
            'can_delete_tdr' => false,
        ]);
    }

    public function upsertTdr(Request $request, int $workorderId): JsonResponse
    {
        $workorder = $this->findWorkorder($workorderId, ['unit']);
        abort_unless($this->canWriteTdrs($workorder, $request->user()), 403);

        $validated = $request->validate([
            'tdr_id' => ['nullable', 'integer'],
            'component_id' => ['required', 'integer', 'exists:components,id'],
            'code_id' => ['required', 'integer', 'exists:codes,id'],
            'necessaries_id' => ['nullable', 'integer', 'exists:necessaries,id'],
            'qty' => ['required', 'integer', 'min:1'],
            'serial_number' => ['nullable', 'string', 'max:255'],
        ]);

        $component = Component::query()->findOrFail((int) $validated['component_id']);
        $this->ensureComponentAvailableForWorkorder($workorder, $component);

        $tdrId = $validated['tdr_id'] ?? null;
        $tdr = $tdrId === null
            ? new Tdr()
            : Tdr::query()
                ->where('workorder_id', $workorder->id)
                ->findOrFail((int) $tdrId);
        $isNew = ! $tdr->exists;
        $data = $this->mobileTdrData($validated, $workorder, $component);

        $tdr->fill($data);
        $tdr->tdr_type = Tdr::query()->make($data)->inferType(
            null,
            (string) (Necessary::query()->where('name', 'Order New')->value('id') ?? ''),
            (string) (Necessary::query()->where('name', 'Repair')->value('id') ?? '')
        );
        $tdr->save();

        if ($this->isMissingCode((int) $validated['code_id'])) {
            $workorder->update(['part_missing' => true]);
        }
        if ($this->isOrderNewNecessary($validated['necessaries_id'] ?? null)) {
            $workorder->update(['new_parts' => true]);
        }

        $tdr->load(['codes', 'necessaries', 'component.media']);

        return $this->ok(
            ['tdr' => $this->tdrPayload($tdr)],
            [],
            $isNew ? 'TDR created.' : 'TDR updated.',
            $isNew ? 201 : 200
        );
    }

    public function storeComponent(Request $request, int $workorderId): JsonResponse
    {
        $workorder = $this->findWorkorder($workorderId, ['unit']);
        $this->forbidReviewGlobalChanges($request);
        $manualId = $workorder->unit?->manual_id;
        if (! $manualId) {
            return $this->fail('Manual not found for selected workorder.', 422);
        }

        $data = $request->validate([
            'ipl_num' => ['required', 'string', 'max:255'],
            'part_number' => ['required', 'string', 'max:255'],
            'eff_code' => ['nullable', 'string', 'in:L,R'],
            'name' => ['required', 'string', 'max:255'],
            'is_bush' => ['nullable', 'boolean'],
            'log_card' => ['nullable', 'boolean'],
            'bush_ipl_num' => ['nullable', 'string', 'max:255'],
            'photo' => ['nullable', 'image', 'max:102400'],
        ]);

        $photo = $request->hasFile('photo')
            ? app(MobileLandscapePhotoProcessor::class)->prepare($request->file('photo'), 'photo')
            : null;

        $component = Component::query()->create([
            'manual_id' => $manualId,
            'ipl_num' => $data['ipl_num'],
            'part_number' => $data['part_number'],
            'eff_code' => $data['eff_code'] ?? null,
            'name' => $data['name'],
            'is_bush' => $request->boolean('is_bush'),
            'log_card' => $request->boolean('log_card'),
            'bush_ipl_num' => $request->boolean('is_bush') ? ($data['bush_ipl_num'] ?? null) : null,
        ]);

        if ($photo !== null) {
            $component->addMedia($photo)->toMediaCollection('components');
        }

        $component->load('media');

        return $this->ok(['component' => $this->componentPayload($component)], [], 'Component created.', 201);
    }

    public function updateComponent(Request $request, Component $component): JsonResponse
    {
        abort_unless($this->reviewAccess()->canAccessComponent($request->user(), $component), 404);
        $this->forbidReviewGlobalChanges($request);

        $data = $request->validate([
            'name' => ['nullable', 'string', 'max:255'],
            'ipl_num' => ['nullable', 'string', 'max:255'],
            'part_number' => ['nullable', 'string', 'max:255'],
            'eff_code' => ['nullable', 'string', 'in:L,R'],
            'is_bush' => ['nullable', 'boolean'],
            'log_card' => ['nullable', 'boolean'],
            'bush_ipl_num' => ['nullable', 'string', 'max:255'],
        ]);

        if ($request->has('is_bush')) {
            $data['is_bush'] = $request->boolean('is_bush');
            if (! $data['is_bush']) {
                $data['bush_ipl_num'] = null;
            }
        }
        if ($request->has('log_card')) {
            $data['log_card'] = $request->boolean('log_card');
        }

        $component->update($data);
        $component->load('media');

        return $this->ok(['component' => $this->componentPayload($component)]);
    }

    public function storeComponentPhoto(Request $request, Component $component): JsonResponse
    {
        abort_unless($this->reviewAccess()->canAccessComponent($request->user(), $component), 404);
        $this->forbidReviewGlobalChanges($request);

        $request->validate([
            'photo' => ['required', 'image', 'max:102400'],
        ]);

        $photo = app(MobileLandscapePhotoProcessor::class)->prepare($request->file('photo'), 'photo');
        $component->clearMediaCollection('components');
        $component->addMedia($photo)->toMediaCollection('components');
        $component->load('media');

        return $this->ok(['component' => $this->componentPayload($component)]);
    }

    public function storeComponentAttachment(Request $request, int $workorderId): JsonResponse
    {
        $workorder = $this->findWorkorder($workorderId);
        $validated = $request->validate([
            'component_id' => ['required', 'exists:components,id'],
            'code_id' => ['required', 'exists:codes,id'],
            'necessaries_id' => ['nullable', 'exists:necessaries,id'],
            'qty' => ['nullable', 'integer', 'min:1'],
            'serial_number' => ['nullable', 'string', 'max:255'],
        ]);

        $tdr = Tdr::query()->create($this->tdrAttachData($validated, $workorder->id, (int) $validated['component_id']));
        $tdr->load(['codes', 'necessaries', 'component.media']);

        return $this->ok(['attachment' => $this->tdrPayload($tdr)], [], 'Part attached.', 201);
    }

    public function updateComponentAttachment(Request $request, Tdr $tdr): JsonResponse
    {
        $this->ensureReviewCanAccessTdr($request, $tdr);

        $validated = $request->validate([
            'code_id' => ['required', 'exists:codes,id'],
            'necessaries_id' => ['nullable', 'exists:necessaries,id'],
            'qty' => ['nullable', 'integer', 'min:1'],
            'serial_number' => ['nullable', 'string', 'max:255'],
        ]);

        $data = $this->tdrAttachData($validated, (int) $tdr->workorder_id, (int) $tdr->component_id);
        unset($data['workorder_id'], $data['component_id']);

        $tdr->update($data);
        $tdr->load(['codes', 'necessaries', 'component.media']);

        return $this->ok(['attachment' => $this->tdrPayload($tdr)]);
    }

    public function deleteComponentAttachment(Request $request, Tdr $tdr): JsonResponse
    {
        $this->ensureReviewCanAccessTdr($request, $tdr);

        $id = $tdr->id;
        $tdr->delete();

        return $this->ok(['id' => $id]);
    }

    public function processes(Request $request, int $workorderId): JsonResponse
    {
        $workorder = $this->findWorkorder($workorderId, [
            'unit',
            'tdrs.component.media',
            'tdrs.tdrProcesses.processName',
        ]);

        $components = $workorder->tdrs
            ->filter(static fn (Tdr $tdr) => (bool) $tdr->component)
            ->groupBy('component_id')
            ->map(function ($group) use ($request) {
                $component = $group->first()->component;
                $processes = $group
                    ->flatMap(fn (Tdr $tdr) => $tdr->tdrProcesses ?? collect())
                    ->values();

                if ($processes->isEmpty()) {
                    return null;
                }

                $payload = $this->componentPayload($component);
                $payload['processes'] = $processes
                    ->map(fn (TdrProcess $process) => $this->tdrProcessPayload($process, $request->user()))
                    ->values();

                return $payload;
            })
            ->filter()
            ->values();

        return $this->ok([
            'workorder' => $this->workorderMiniPayload($workorder),
            'components' => $components,
        ]);
    }

    public function updateTdrProcessDates(Request $request, TdrProcess $tdrProcess)
    {
        $tdrProcess->loadMissing(['tdr.workorder', 'processName']);
        abort_unless($tdrProcess->tdr?->workorder !== null, 404);
        abort_unless($this->reviewAccess()->canAccessWorkorder($request->user(), $tdrProcess->tdr->workorder), 404);

        $permissions = $this->processDatePermissions($request->user(), $tdrProcess);
        if (($request->exists('date_start') && ! $permissions['can_edit_start'])
            || ($request->exists('date_finish') && ! $permissions['can_edit_finish'])
            || ($request->exists('date_promise') && ! $permissions['can_edit_promise'])) {
            abort(403);
        }

        $request->headers->set('Accept', 'application/json');
        $request->headers->set('X-Requested-With', 'XMLHttpRequest');

        $source = (string) $request->input('source', '');
        if ($source === 'paint') {
            $paintWorkorderId = $request->integer('paint_workorder_id');
            if (! $paintWorkorderId) {
                $ambiguousProcessId = WorkorderStdProcess::query()
                    ->whereKey($tdrProcess->id)->where('std_type', 'paint')->exists();
                abort_if($ambiguousProcessId, 422, 'This Paint process ID is ambiguous. Reload Paint and try again.');
                $paintWorkorderId = (int) $tdrProcess->tdr->workorder_id;
            }
            $request->merge(['from_paint_index' => 1, 'paint_workorder_id' => $paintWorkorderId]);
        } elseif ($source === 'machining') {
            $request->merge(['from_machining_index' => 1]);
        }

        $response = app(TdrProcessController::class)->updateDate($request, $tdrProcess);
        $status = method_exists($response, 'getStatusCode') ? $response->getStatusCode() : 200;

        if (! method_exists($response, 'getData')) {
            return $response;
        }

        $payload = $response->getData(true);
        if ($status >= 400 || ! ($payload['success'] ?? false)) {
            return $this->fail($payload['message'] ?? 'Process date update failed.', $status, $payload['errors'] ?? []);
        }

        $tdrProcess->refresh()->loadMissing(['processName']);

        return $this->ok([
            'process' => $this->tdrProcessPayload($tdrProcess, $request->user()),
            'updated_by' => $payload['user'] ?? null,
            'date_start_user' => $payload['date_start_user'] ?? null,
            'date_finish_user' => $payload['date_finish_user'] ?? null,
            'paint_queue_changed' => (bool) ($payload['paint_queue_changed'] ?? false),
        ]);
    }

    public function materials(Request $request): JsonResponse
    {
        $search = trim((string) $request->query('search', ''));
        $query = Material::query()->orderBy('code');
        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('code', 'like', "%{$search}%")
                    ->orWhere('material', 'like', "%{$search}%")
                    ->orWhere('specification', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%");
            });
        }

        return $this->ok([
            'items' => $query->get()->map(fn (Material $material) => $this->materialPayload($material))->values(),
        ]);
    }

    public function updateMaterial(Request $request, Material $material): JsonResponse
    {
        $this->forbidReviewGlobalChanges($request);
        $data = $request->validate([
            'description' => ['nullable', 'string', 'max:5000'],
        ]);

        $material->description = $data['description'] ?? '';
        $material->save();

        return $this->ok(['material' => $this->materialPayload($material)]);
    }

    public function paint(Request $request): JsonResponse
    {
        abort_unless($request->user()?->roleIs(['Paint', 'Admin', 'Manager']), 403);

        $workordersQuery = Workorder::query()
            ->whereNotNull('approve_at')
            ->whereNull('done_at')
            ->where('is_draft', 0)
            ->with([
                'user:id,name,selection_name_order',
                'unit.manual.plane:id,type',
                'tdrs' => function ($q) {
                    $q->with([
                        'component:id,part_number,name,ipl_num',
                        'tdrProcesses.processName',
                    ]);
                },
            ])
            ->orderByRaw('CASE WHEN paint_queue_order IS NULL THEN 1 ELSE 0 END ASC')
            ->orderBy('paint_queue_order', 'asc')
            ->orderBy('number', 'asc');

        $workorders = $this->reviewAccess()->applyWorkorderScope($workordersQuery, $request->user())->get();

        $rows = app(PaintIndexRowsBuilder::class)->build($workorders);
        $lostPartsQuery = Paint::query()
            ->with(['user:id,name,selection_name_order', 'media'])
            ->latest();
        if ($this->reviewAccess()->isReviewUser($request->user())) {
            $lostPartsQuery->where('user_id', $request->user()->id);
        }
        $lostParts = $lostPartsQuery->limit(100)->get();
        $activeTab = $request->query('tab', 'wo') === 'lost' ? 'lost' : 'wo';

        return $this->ok([
            'menu_mode' => 'paint',
            'active_tab' => $activeTab,
            'tabs' => [
                ['key' => 'wo', 'label' => 'WO'],
                ['key' => 'lost', 'label' => 'Lost'],
            ],
            'top_menu' => $this->topMenuForMode($request->user(), 'paint'),
            'rows' => collect($rows)->map(fn (object $row) => $this->paintRowPayload($row))->values(),
            'lost_parts' => $lostParts->map(fn (Paint $paint) => $this->paintLostPayload($paint))->values(),
            'ui_state' => [
                'hide_closed_default' => false,
                'owner_message_max_length' => 1000,
            ],
        ]);
    }

    public function storePaintLost(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user?->roleIs(['Paint', 'Admin', 'Manager']), 403);

        $validated = $request->validate([
            'part_number' => ['required', 'string', 'max:255'],
            'serial_number' => ['nullable', 'string', 'max:255'],
            'comment' => ['nullable', 'string', 'max:2000'],
            'photo' => ['required', 'image', 'max:10240'],
        ]);

        $photo = app(MobileLandscapePhotoProcessor::class)->prepare($request->file('photo'), 'photo');

        $paint = Paint::query()->create([
            'user_id' => $user->id,
            'part_number' => trim($validated['part_number']),
            'serial_number' => trim((string) ($validated['serial_number'] ?? '')) ?: null,
            'comment' => trim((string) ($validated['comment'] ?? '')) ?: null,
        ]);

        $paint->addMedia($photo)->toMediaCollection('lost');
        $paint->load(['user:id,name,selection_name_order', 'media']);

        return $this->ok([
            'lost_part' => $this->paintLostPayload($paint),
        ], [], 'Lost part added.', 201);
    }

    public function deletePaintLost(Request $request, Paint $paint): JsonResponse
    {
        $user = $request->user();
        abort_unless($user?->roleIs(['Paint', 'Admin', 'Manager']), 403);
        abort_unless($this->reviewAccess()->canAccessPaint($user, $paint), 404);

        $mediaIds = $paint->media()->pluck('id')->map(static fn ($id) => (int) $id)->values()->all();
        activity('paint_lost_delete')
            ->causedBy($user)
            ->performedOn($paint)
            ->event('deleted')
            ->withProperties([
                'paint_id' => (int) $paint->id,
                'part_number' => (string) ($paint->part_number ?? ''),
                'serial_number' => (string) ($paint->serial_number ?? ''),
                'comment' => (string) ($paint->comment ?? ''),
                'owner_user_id' => (int) ($paint->user_id ?? 0),
                'media_ids' => $mediaIds,
                'source' => 'api.mobile.paint.lost',
            ])
            ->log('Paint lost image deleted');

        $id = (int) $paint->id;
        $paint->delete();

        return $this->ok(['id' => $id]);
    }

    public function sendPaintOwnerMessage(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user?->roleIs(['Paint', 'Admin', 'Manager']), 403);

        $data = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'message' => ['required', 'string', 'max:1000'],
        ]);

        if ((int) $data['user_id'] === (int) $user->id) {
            return $this->fail('You cannot send message to yourself.', 422, [
                'user_id' => ['You cannot send message to yourself.'],
            ]);
        }

        $recipient = User::query()->findOrFail((int) $data['user_id']);
        abort_unless($this->reviewAccess()->canMessageUser($user, $recipient), 403);
        $prefs = $recipient->notification_prefs ?? [];
        $mutedUsers = $prefs['muted_users'] ?? [];
        if (in_array((int) $user->id, $mutedUsers, true)) {
            return $this->fail('Recipient blocked you.', 403, [
                'user_id' => ['Recipient blocked you.'],
            ]);
        }

        $recipient->notify(new NewMessageNotification(
            fromUserId: (int) $user->id,
            fromName: (string) $user->selection_name,
            text: (string) $data['message']
        ));

        return $this->ok([
            'recipient' => ['id' => $recipient->id, 'name' => $recipient->selection_name],
        ], [], 'Message sent.');
    }

    public function machining(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user?->roleIs(['Machining', 'Admin', 'Manager']), 403);

        $onlyMyWo = $request->boolean('my_wo');
        $workorders = $this->reviewAccess()->applyWorkorderScope($this->mobileMachiningWorkordersQuery(), $user)->get();
        $rows = $this->buildMobileMachiningFilteredRows($workorders, $user, $onlyMyWo)
            ->filter(static fn (object $row) => ! self::mobileMachiningDatePresent($row->date_finish ?? null))
            ->values();
        $woList = $this->aggregateMobileMachiningWorkorderList($rows);

        return $this->ok([
            'menu_mode' => 'machining',
            'top_menu' => $this->topMenuForMode($user, 'machining'),
            'my_wo' => $onlyMyWo,
            'items' => $woList->map(fn (object $entry) => [
                'workorder' => $this->workorderMiniPayload($entry->workorder),
                'queue_display' => $entry->queue_display,
            ])->values(),
            'ui_state' => [
                'show_my_wo_toggle' => true,
            ],
        ]);
    }

    public function machiningWorkorder(Request $request, int $workorderId): JsonResponse
    {
        $user = $request->user();
        abort_unless($user?->roleIs(['Machining', 'Admin', 'Manager']), 403);

        $workorder = Workorder::query()
            ->with(array_merge([
                'user:id,name,selection_name_order',
                'customer:id,name',
            ], $this->mobileMachiningRelations()))
            ->findOrFail($workorderId);
        abort_unless($this->reviewAccess()->canAccessWorkorder($user, $workorder), 404);
        abort_unless($workorder->isOpenForMachiningBoard(), 404);

        $ctx = $this->mobileMachiningWorkorderContextCore($workorder, $user, $request->boolean('my_wo'));
        abort_if($ctx === null, 403, 'This work order is not on the machining board or has no machining steps.');

        $stepMachinistIds = $ctx['detailItems']
            ->flatMap(static function ($item) {
                if (($item->kind ?? '') === 'step_group' && isset($item->steps)) {
                    return $item->steps;
                }

                return collect([$item]);
            })
            ->filter(static fn ($item) => ($item->kind ?? '') === 'step' && ($item->step ?? null) !== null)
            ->map(static fn ($item) => (int) ($item->display_machinist_user_id ?? $item->step->machinist_user_id ?? 0))
            ->filter(static fn ($id) => $id > 0)
            ->unique()
            ->values();

        $machinistNames = [];
        if ($stepMachinistIds->isNotEmpty()) {
            $machinistNames = User::query()
                ->withTrashed()
                ->whereIn('id', $stepMachinistIds->all())
                ->get(['id', 'name', 'selection_name_order'])
                ->mapWithKeys(static fn (User $u) => [(int) $u->id => trim($u->selection_name)])
                ->all();
        }

        return $this->ok([
            'menu_mode' => 'machining',
            'top_menu' => $this->topMenuForMode($user, 'machining'),
            'workorder' => $this->workorderMiniPayload($ctx['workorder']),
            'detail_items' => $ctx['detailItems']->map(fn (object $item) => $this->machiningDetailItemPayload($item, $user, $machinistNames))->values(),
            'media' => [
                'machining_photo_count' => $this->workorderMediaCount($ctx['workorder'], 'Machining', 'image/'),
                'pdf_count' => $this->workorderMediaCount($ctx['workorder'], 'pdfs'),
            ],
            'ui_state' => [
                'show_hide_closed_toggle' => true,
            ],
        ]);
    }

    public function updateMachiningStep(Request $request, MachiningWorkStep $machiningWorkStep): JsonResponse
    {
        $user = $request->user();
        abort_unless($user?->roleIs(['Machining', 'Admin', 'Manager']), 403);
        abort_unless($this->reviewAccess()->canAccessMachiningStep($user, $machiningWorkStep), 404);
        abort_unless((int) ($machiningWorkStep->machinist_user_id ?? 0) === (int) $user->id && (int) $user->id > 0, 403);

        $response = app(AdminMachiningController::class)->updateMachiningWorkStep($request, $machiningWorkStep);
        if (! $response instanceof JsonResponse) {
            return $this->fail('Step update failed.', 500);
        }

        $payload = $response->getData(true);
        $status = $response->getStatusCode();
        if ($status >= 400 || ! ($payload['success'] ?? false)) {
            return $this->fail($payload['message'] ?? 'Step update failed.', $status, $payload['errors'] ?? []);
        }

        $machiningWorkStep->refresh();

        return $this->ok([
            'step' => $this->machiningStepPayload($machiningWorkStep),
            'date_start' => optional($machiningWorkStep->date_start)?->format('Y-m-d'),
            'date_finish' => optional($machiningWorkStep->date_finish)?->format('Y-m-d'),
        ]);
    }

    public function storeMachiningWorkorderPhoto(Request $request, int $workorderId): JsonResponse
    {
        $user = $request->user();
        abort_unless($user?->roleIs(['Machining', 'Admin', 'Manager']), 403);

        $workorder = $this->findWorkorder($workorderId);
        abort_unless($workorder->isOpenForMachiningBoard(), 404);
        abort_unless($this->mobileMachiningWorkorderContextCore($workorder, $user, false) !== null, 403);

        $request->validate([
            'photos' => ['required', 'array', 'min:1'],
            'photos.*' => ['file', 'image', 'max:15360'],
        ]);

        $photos = app(MobileLandscapePhotoProcessor::class)
            ->prepareMany($request->file('photos', []), 'photos');
        foreach ($photos as $photo) {
            app(WorkorderPhotoStorageService::class)->store($workorder, $photo, 'Machining');
        }

        return $this->ok([
            'machining_photo_count' => $this->workorderMediaCount($workorder, 'Machining', 'image/'),
            'pdf_count' => $this->workorderMediaCount($workorder, 'pdfs'),
        ]);
    }

    public function machiningWorkorderPhotos(Request $request, int $workorderId): JsonResponse
    {
        $user = $request->user();
        abort_unless($user?->roleIs(['Machining', 'Admin', 'Manager']), 403);

        $workorder = $this->findWorkorder($workorderId);
        abort_unless($workorder->isOpenForMachiningBoard(), 404);
        abort_unless($this->mobileMachiningWorkorderContextCore($workorder, $user, false) !== null, 403);

        $photos = collect();
        foreach ($workorder->getMedia('Machining') as $media) {
            if (! $media->mime_type || ! str_starts_with($media->mime_type, 'image/')) {
                continue;
            }
            $photos->push($this->mediaPayload($media));
        }

        return $this->ok(['items' => $photos->values()]);
    }

    public function storeMachiningWorkorderDocPdf(Request $request, int $workorderId): JsonResponse
    {
        $user = $request->user();
        abort_unless($user?->roleIs(['Machining', 'Admin', 'Manager']), 403);

        $workorder = $this->findWorkorder($workorderId);
        abort_unless($workorder->isOpenForMachiningBoard(), 404);
        abort_unless($this->mobileMachiningWorkorderContextCore($workorder, $user, false) !== null, 403);

        $request->validate([
            'image' => ['required', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:15360'],
        ]);

        $file = $request->file('image');
        $mime = (string) $file->getMimeType();
        $path = $file->getRealPath();
        $raw = $path && is_readable($path) ? (string) file_get_contents($path) : (string) $file->getContent();
        if ($raw === '') {
            return $this->fail('Could not read the uploaded image.', 422);
        }

        try {
            $binary = $this->buildMachiningWorkorderDocPdfBinary($raw, $mime);
        } catch (\Throwable $e) {
            report($e);

            return $this->fail('Failed to build PDF. Try a smaller image.', 500);
        }

        $filename = 'wo_' . $workorder->number . '_machining_doc_' . now()->format('Ymd_Hi') . '_' . Str::random(3) . '.pdf';
        $label = 'Machining doc ' . now()->format('Y-m-d H:i');

        $media = $workorder
            ->addMediaFromString($binary)
            ->usingFileName($filename)
            ->toMediaCollection('pdfs');
        $media->setCustomProperty('document_name', $label);
        $media->setCustomProperty('source', 'mobile_machining_doc');
        $media->name = $label;
        $media->save();

        return $this->ok([
            'media' => $this->mediaPayload($media),
            'machining_photo_count' => $this->workorderMediaCount($workorder, 'Machining', 'image/'),
            'pdf_count' => $this->workorderMediaCount($workorder, 'pdfs'),
        ]);
    }

    public function machiningWorkorderPdfs(Request $request, int $workorderId): JsonResponse
    {
        $user = $request->user();
        abort_unless($user?->roleIs(['Machining', 'Admin', 'Manager']), 403);

        $workorder = $this->findWorkorder($workorderId);
        abort_unless($workorder->isOpenForMachiningBoard(), 404);
        abort_unless($this->mobileMachiningWorkorderContextCore($workorder, $user, false) !== null, 403);

        $items = app(EcDocumentLibrary::class)->pdfs($workorder)->map(function ($media) {
            return array_merge($this->mediaPayload($media), [
                'label' => EcDocumentLibrary::woName($media),
            ]);
        })->values();

        return $this->ok(['items' => $items]);
    }

    public function deleteMachiningWorkorderMedia(Request $request, int $workorderId, Media $media): JsonResponse
    {
        abort_if(EcDocumentLibrary::isEc($media), 403);
        $user = $request->user();
        abort_unless($user?->roleIs(['Machining', 'Admin', 'Manager']), 403);

        $workorder = $this->findWorkorder($workorderId);
        abort_unless($workorder->isOpenForMachiningBoard(), 404);
        abort_unless($this->mobileMachiningWorkorderContextCore($workorder, $user, false) !== null, 403);

        abort_unless(
            (int) $media->model_id === (int) $workorder->id
            && $media->model_type === $workorder->getMorphClass()
            && in_array($media->collection_name, ['Machining', 'pdfs'], true),
            404
        );
        if ($media->collection_name === 'Machining') {
            abort_unless($media->mime_type && str_starts_with($media->mime_type, 'image/'), 404);
        }

        $id = (int) $media->id;
        $media->delete();

        return $this->ok(['id' => $id]);
    }

    public function mediaFile(Request $request, Media $media, string $variant = 'file')
    {
        abort_unless($this->canAccessMedia($request, $media), 404);
        if (EcDocumentLibrary::isEc($media)) {
            $library = app(EcDocumentLibrary::class);
            abort_unless($library->canRead($media), 404);
            return response()->file($library->filePath($media), ['Cache-Control' => 'private, no-store']);
        }

        if ($variant === 'thumb') {
            $thumbPath = $media->mime_type && str_starts_with($media->mime_type, 'image/')
                ? $media->getPath('thumb')
                : null;
            $path = $thumbPath && file_exists($thumbPath)
                ? $thumbPath
                : $media->getPath();
        } else {
            $path = $media->getPath();
        }

        if (! $path || ! file_exists($path)) {
            $path = public_path('img/noimage.png');
        }

        $response = response()->file($path);
        if ($media->model_type === (new Workorder())->getMorphClass()
            && str_starts_with((string) $media->mime_type, 'image/')) {
            $response->headers->set('Cache-Control', 'private, no-store, max-age=0');
            $response->headers->remove('Last-Modified');
            $response->headers->remove('ETag');
        }

        return $response;
    }

    protected function canAccessMedia(Request $request, Media $media): bool
    {
        if ($media->model_type === (new Paint())->getMorphClass() && $this->reviewAccess()->isReviewUser($request->user())) {
            $paint = Paint::find($media->model_id);

            return $paint !== null && $request->user()->roleIs(['Paint', 'Admin', 'Manager'])
                && $this->reviewAccess()->canAccessPaint($request->user(), $paint);
        }
        if ($media->model_type === (new Workorder())->getMorphClass()) {
            $workorder = Workorder::withDrafts()->find($media->model_id);

            return $workorder !== null
                && $this->reviewAccess()->canAccessWorkorder($request->user(), $workorder);
        }

        if ($media->model_type === (new Component())->getMorphClass()) {
            $component = Component::query()->find($media->model_id);

            return $component !== null
                && $this->reviewAccess()->canAccessComponent($request->user(), $component);
        }

        if ($media->model_type === (new User())->getMorphClass()) {
            return (int) $media->model_id === (int) $request->user()->id
                || (bool) $request->user()->isSystemAdmin();
        }

        return false;
    }

    protected function tdrAttachData(array $validated, int $workorderId, int $componentId): array
    {
        $code = Code::query()->find((int) $validated['code_id']);
        $isMissing = $code && stripos((string) $code->name, 'missing') !== false;
        $useTdr = $isMissing ? 0 : 1;
        $useProcessForms = $isMissing ? 0 : 1;

        $data = [
            'workorder_id' => $workorderId,
            'component_id' => $componentId,
            'codes_id' => (int) $validated['code_id'],
            'necessaries_id' => null,
            'qty' => 1,
            'serial_number' => null,
            'order_component_id' => null,
            'use_tdr' => $useTdr,
            'use_process_forms' => $useProcessForms,
        ];

        if ($isMissing) {
            $data['qty'] = (int) ($validated['qty'] ?? 1);

            return $data;
        }

        if (! empty($validated['necessaries_id'])) {
            $data['necessaries_id'] = (int) $validated['necessaries_id'];
            $necessary = Necessary::query()->find((int) $validated['necessaries_id']);
            $necessaryName = strtolower(trim((string) ($necessary?->name ?? '')));

            if ($necessaryName === 'order new') {
                $data['use_tdr'] = 1;
                $data['use_process_forms'] = 0;
                $data['order_component_id'] = $componentId;
                $data['qty'] = (int) ($validated['qty'] ?? 1);
            } elseif (str_contains($necessaryName, 'repair')) {
                $data['serial_number'] = $validated['serial_number'] ?? null;
            } elseif (str_contains($necessaryName, 'order') && str_contains($necessaryName, 'new')) {
                $data['qty'] = (int) ($validated['qty'] ?? 1);
            }
        }

        return $data;
    }

    protected function canWriteTdrs(Workorder $workorder, ?User $user): bool
    {
        return $user?->roleIs(['Admin', 'Manager', 'Team Leader', 'Technician']) ?? false;
    }

    protected function ensureComponentAvailableForWorkorder(Workorder $workorder, Component $component): void
    {
        $isFromWorkorderManual = (int) ($workorder->unit?->manual_id ?? 0) === (int) $component->manual_id;
        $isAlreadyAttached = $workorder->tdrs()
            ->where('component_id', $component->id)
            ->exists();

        $isInWorkScope = app(\App\Services\WorkorderPartScopeResolver::class)
            ->allowsComponent($workorder, (int) $component->id);

        if ((! $isFromWorkorderManual || ! $isInWorkScope) && ! $isAlreadyAttached) {
            throw ValidationException::withMessages([
                'component_id' => ['The selected component is not available for this workorder.'],
            ]);
        }
    }

    protected function mobileTdrData(array $validated, Workorder $workorder, Component $component): array
    {
        $code = Code::query()->findOrFail((int) $validated['code_id']);
        $necessary = isset($validated['necessaries_id'])
            ? Necessary::query()->find((int) $validated['necessaries_id'])
            : null;
        $codeName = mb_strtolower(trim((string) $code->name));
        $necessaryName = mb_strtolower(trim((string) ($necessary?->name ?? '')));

        if ($codeName === 'manufacture') {
            throw ValidationException::withMessages([
                'code_id' => ['Manufacture TDRs must be created from the desktop form because they create paired records.'],
            ]);
        }

        $isMissing = $this->isMissingCode((int) $code->id);
        $isOrderNew = $necessaryName === 'order new';

        return [
            'workorder_id' => $workorder->id,
            'component_id' => $component->id,
            'codes_id' => $code->id,
            'necessaries_id' => $necessary?->id,
            'qty' => (int) $validated['qty'],
            'serial_number' => $validated['serial_number'] ?? null,
            'order_component_id' => $isOrderNew ? $component->id : null,
            'use_tdr' => ! $isMissing,
            'use_process_forms' => ! $isMissing && ! $isOrderNew,
        ];
    }

    protected function isMissingCode(int $codeId): bool
    {
        $name = Code::query()->whereKey($codeId)->value('name');

        return str_contains(mb_strtolower(trim((string) $name)), 'missing');
    }

    protected function isOrderNewNecessary(?int $necessaryId): bool
    {
        if (! $necessaryId) {
            return false;
        }

        return mb_strtolower(trim((string) Necessary::query()->whereKey($necessaryId)->value('name'))) === 'order new';
    }

    protected function findWorkorder(int $id, array $with = []): Workorder
    {
        if (! in_array('main.task', $with, true)) {
            $with[] = 'main.task';
        }

        $workorder = Workorder::withDrafts()
            ->with($with)
            ->findOrFail($id);

        abort_unless($this->reviewAccess()->canAccessWorkorder(request()->user(), $workorder), 404);

        return $workorder;
    }

    protected function userPayload(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->selection_name,
            'email' => $user->email,
            'password_change_required' => $user->requiresImmediatePasswordChange(),
            'temporary_password_active' => $user->hasActiveTemporaryPassword(),
            'temporary_password_expires_at' => $user->temporary_password_expires_at?->toIso8601String(),
            'role' => $user->roleName(),
            'team' => $user->team ? ['id' => $user->team->id, 'name' => $user->team->name] : null,
            'capabilities' => [
                'can_update_storage' => $user->roleIs(['Shipping', 'Manager', 'Admin']),
                'can_update_arrival_box' => $user->roleIs(['Shipping', 'Manager', 'Admin']),
                'can_create_draft' => $this->canCreateDraft($user),
                'can_use_paint' => $user->roleIs(['Paint', 'Admin', 'Manager']),
                'can_use_machining' => $user->roleIs(['Machining', 'Admin', 'Manager']),
                'can_edit_restricted_task_finish' => $user->hasAnyRole('Admin|Manager'),
                'can_view_all_workorders' => ! $this->reviewAccess()->isReviewUser($user),
                'can_view_done_workorders' => ! $this->reviewAccess()->isReviewUser($user),
            ],
        ];
    }

    protected function profilePayload(User $user): array
    {
        return [
            'can_change_team' => $user->canChangeOwnTeam(),
            'id' => $user->id,
            'name' => $user->name,
            'phone' => $user->phone,
            'birthday' => optional($user->birthday)?->format('Y-m-d'),
            'email' => $user->email,
            'password_change_required' => $user->requiresImmediatePasswordChange(),
            'temporary_password_active' => $user->hasActiveTemporaryPassword(),
            'temporary_password_expires_at' => $user->temporary_password_expires_at?->toIso8601String(),
            'stamp' => $user->stamp,
            'team' => $user->team ? $this->teamPayload($user->team) : null,
            'avatar' => $user->relationLoaded('media')
                ? $this->firstMediaPayload($user->media->where('collection_name', 'avatar'))
                : null,
        ];
    }

    protected function teamPayload(Team $team): array
    {
        return [
            'id' => $team->id,
            'name' => $team->name,
        ];
    }

    protected function workorderListPayload(Workorder $workorder, User $user): array
    {
        return array_merge($this->workorderMiniPayload($workorder), [
            'is_done' => $workorder->isDoneInList(),
            'owned_by_current_user' => (int) $workorder->user_id === (int) $user->id,
            'customer' => $workorder->customer ? ['id' => $workorder->customer->id, 'name' => $workorder->customer->name] : null,
            'unit' => $this->unitPayload($workorder->unit),
        ]);
    }

    protected function workorderMiniPayload(Workorder $workorder): array
    {
        return [
            'id' => $workorder->id,
            'number' => (int) $workorder->number,
            'number_display' => number_format((int) $workorder->number, 0, '', ' '),
            'is_draft' => (bool) $workorder->is_draft,
            'is_done' => $workorder->isDone(),
            'done_at' => optional($workorder->doneDate())?->format('Y-m-d'),
            'open_at' => optional($workorder->open_at)?->format('Y-m-d'),
            'approved' => (bool) $workorder->approve_at,
        ];
    }

    protected function workorderDetailPayload(Workorder $workorder, User $user): array
    {
        return array_merge($this->workorderMiniPayload($workorder), [
            'owner' => $workorder->user ? ['id' => $workorder->user->id, 'name' => $workorder->user->selection_name] : null,
            'serial_number' => $workorder->serial_number,
            'description' => $workorder->displayDescription(),
            'customer_po' => $workorder->customer_po,
            'customer' => $workorder->customer ? ['id' => $workorder->customer->id, 'name' => $workorder->customer->name] : null,
            'instruction' => $workorder->instruction ? ['id' => $workorder->instruction->id, 'name' => $workorder->instruction->name] : null,
            'unit' => $this->unitPayload($workorder->unit),
            'approve_at' => optional($workorder->approve_at)?->format('Y-m-d'),
            'approve_name' => $workorder->approve_name ?? null,
            'storage' => [
                'rack' => $workorder->storage_rack,
                'level' => $workorder->storage_level,
                'column' => $workorder->storage_column,
                'location' => $workorder->storage_location,
                'can_update' => $user->roleIs(['Shipping', 'Manager', 'Admin']),
            ],
            'arrival_box' => $this->arrivalBoxPayload($workorder, $user),
            'media_groups' => collect($this->mediaGroups())->map(function ($label, $key) use ($workorder) {
                $items = $workorder->getMedia((string) $key);

                return [
                    'key' => (string) $key,
                    'label' => $label,
                    'count' => $items->count(),
                    'media' => $this->mediaPayloads($items),
                ];
            })->values(),
        ]);
    }

    protected function unitPayload(?Unit $unit): ?array
    {
        if (! $unit) {
            return null;
        }

        return [
            'id' => $unit->id,
            'part_number' => $unit->part_number,
            'name' => $unit->name,
            'description' => $unit->description,
            'manual_id' => $unit->manual_id,
            'manual' => $unit->manual ? [
                'id' => $unit->manual->id,
                'number' => $unit->manual->number,
                'lib' => $unit->manual->lib ?? null,
            ] : null,
            'verified' => (bool) $unit->verified,
        ];
    }

    protected function arrivalBoxPayload(Workorder $workorder, User $user): array
    {
        return [
            'status' => $workorder->arrival_box_status,
            'status_label' => $this->arrivalBoxStatusLabel($workorder->arrival_box_status),
            'notes' => $workorder->arrival_box_notes,
            'recorded_by' => $workorder->arrival_box_recorded_by,
            'recorded_at' => optional($workorder->arrival_box_recorded_at)?->toIso8601String(),
            'can_update' => $user->roleIs(['Shipping', 'Manager', 'Admin']),
        ];
    }

    protected function arrivalBoxStatusLabel(?string $status): string
    {
        return match ($status) {
            'ok' => 'OK',
            'easy' => 'Light repair',
            'medium' => 'Medium repair',
            'hard' => 'Hard repair',
            'replace' => 'New box',
            default => '',
        };
    }

    protected function componentPayload(?Component $component, $tdrs = null): ?array
    {
        if (! $component) {
            return null;
        }

        return [
            'id' => $component->id,
            'name' => $component->name,
            'ipl_num' => $component->ipl_num,
            'part_number' => $component->part_number,
            'eff_code' => $component->eff_code,
            'is_bush' => (bool) $component->is_bush,
            'bush_ipl_num' => $component->bush_ipl_num,
            'log_card' => (bool) $component->log_card,
            'text' => trim(($component->ipl_num ?: '-') . ' | ' . ($component->part_number ?: '-') . ' | ' . ($component->name ?: '')),
            'photo' => $component->relationLoaded('media') ? $this->firstMediaPayload($component->media->where('collection_name', 'components')) : null,
            'tdrs' => $tdrs ? collect($tdrs)->map(fn (Tdr $tdr) => $this->tdrPayload($tdr))->values() : [],
        ];
    }

    protected function tdrPayload(Tdr $tdr): array
    {
        return [
            'id' => $tdr->id,
            'component_id' => $tdr->component_id,
            'code_id' => $tdr->codes_id,
            'code_name' => $tdr->codes?->name,
            'necessaries_id' => $tdr->necessaries_id,
            'necessaries_name' => $tdr->necessaries?->name,
            'qty' => $tdr->qty,
            'serial_number' => $tdr->serial_number,
            'use_tdr' => (bool) $tdr->use_tdr,
            'use_process_forms' => (bool) $tdr->use_process_forms,
        ];
    }

    protected function tdrProcessPayload(TdrProcess $process, ?User $user = null): array
    {
        $permissions = $this->processDatePermissions($user, $process);

        return [
            'id' => $process->id,
            'name' => $process->processName?->name,
            'process_name_id' => $process->process_names_id,
            'description' => $process->description,
            'notes' => $process->notes,
            'repair_order' => $process->repair_order,
            'date_start' => optional($process->date_start)?->format('Y-m-d'),
            'date_finish' => optional($process->date_finish)?->format('Y-m-d'),
            'date_promise' => optional($process->date_promise)?->format('Y-m-d'),
            'can_edit_start' => $permissions['can_edit_start'],
            'can_edit_finish' => $permissions['can_edit_finish'],
            'can_edit_promise' => $permissions['can_edit_promise'],
        ];
    }

    /** Hook: which general-task groups the mobile tasks screen returns.
     *  The shared (iOS) contour keeps the historical behaviour — all groups;
     *  the Android contour overrides this with the desktop visibility rules. */
    protected function mobileVisibleGeneralTasks(?User $user): \Illuminate\Support\Collection
    {
        return GeneralTask::inCatalog()->orderBy('sort_order')->orderBy('id')->get();
    }

    /** Hook: which tasks of a group the mobile tasks screen returns. */
    protected function mobileVisibleTasks(\Illuminate\Support\Collection $tasks, ?User $user): \Illuminate\Support\Collection
    {
        return $tasks->values();
    }

    /** @return array{can_edit_dates: bool, can_edit_start: bool, can_edit_finish: bool, restricted_finish: bool, restriction_code: ?string} */
    protected function taskDatePermissions(User $user, Task $task): array
    {
        $taskKey = ProcessName::normalizedNameKey($task->name);
        $managerOnly = in_array($taskKey, [
            'approved',
            'completed',
            'wosubmittedforquote',
            'wosubmittedforquate',
            'postdisassemblyinspection',
            'waitrecords',
            'inquotation',
            'finalinspection',
        ], true)
            || $task->workflowName() === Task::FINAL_INSPECTION
            // Keep the production locks on older tasks alongside the name-based rules.
            || in_array($task->id, array_map('intval', config('mains.restricted_date_task_ids', [])), true);
        $canEditDates = ! $managerOnly || $user->hasAnyRole('Admin|Manager');

        return [
            'can_edit_dates' => $canEditDates,
            'can_edit_start' => (bool) $task->task_has_start_date && $canEditDates,
            'can_edit_finish' => $canEditDates,
            'restricted_finish' => $managerOnly,
            'restriction_code' => in_array($taskKey, ['wosubmittedforquote', 'wosubmittedforquate'], true)
                ? 'manager_only_quote_submission_dates'
                : ($managerOnly ? 'manager_only_task_dates' : null),
        ];
    }

    /** @return array{can_edit_start: bool, can_edit_finish: bool, can_edit_promise: bool} */
    protected function processDatePermissions(?User $user, TdrProcess $process): array
    {
        $process->loadMissing('processName');
        // The process-name catalogue is the ownership boundary: these names
        // are entered by shop staff, while every other process is supplied by
        // Quantum and must remain read-only even before Quantum has dates.
        $canEdit = (bool) ($process->processName?->allowsManualDateEditing() ?? false);
        $isPaint = strtolower(trim((string) $process->processName?->identityName())) === 'paint';

        return [
            'can_edit_start' => $canEdit,
            'can_edit_finish' => $canEdit && (! $isPaint || ($user?->canEditPaintFinishDate() ?? false)),
            'can_edit_promise' => $canEdit,
        ];
    }

    protected function ensureReviewCanAccessTdr(Request $request, Tdr $tdr): void
    {
        $tdr->loadMissing('workorder');
        abort_unless($tdr->workorder !== null, 404);
        abort_unless($this->reviewAccess()->canAccessWorkorder($request->user(), $tdr->workorder), 404);
    }

    protected function reviewAccess(): MobileReviewAccess
    {
        return app(MobileReviewAccess::class);
    }

    protected function canCreateDraft(User $user): bool
    {
        return $user->roleIs(['Shipping', 'Manager', 'Admin']) && ! $this->reviewAccess()->isReviewUser($user);
    }

    protected function forbidReviewGlobalChanges(Request $request): void
    {
        abort_if($this->reviewAccess()->isReviewUser($request->user()), 403,
            'Review accounts can change only their configured work orders, not create orders or change shared catalogs.');
    }

    protected function mainPayload(Main $main): array
    {
        return [
            'id' => $main->id,
            'task_id' => $main->task_id,
            'general_task_id' => $main->general_task_id,
            'date_start' => optional($main->date_start)?->format('Y-m-d'),
            'date_finish' => optional($main->date_finish)?->format('Y-m-d'),
            'ignore_row' => (bool) $main->ignore_row,
            'user' => $main->user ? ['id' => $main->user->id, 'name' => $main->user->selection_name] : null,
        ];
    }

    protected function emptyMainPayload(Task $task): array
    {
        return [
            'id' => null,
            'task_id' => $task->id,
            'general_task_id' => $task->general_task_id,
            'date_start' => null,
            'date_finish' => null,
            'ignore_row' => false,
            'user' => null,
        ];
    }

    protected function materialPayload(Material $material): array
    {
        return [
            'id' => $material->id,
            'code' => $material->code,
            'material' => $material->material,
            'specification' => $material->specification,
            'description' => $material->description,
        ];
    }

    protected function mediaPayloads($media): array
    {
        return collect($media)->reject(fn (Media $item) => EcDocumentLibrary::isEc($item))
            ->map(fn (Media $item) => $this->mediaPayload($item))->values()->all();
    }

    protected function firstMediaPayload($media): ?array
    {
        $first = collect($media)->first();

        return $first ? $this->mediaPayload($first) : null;
    }

    protected function mediaPayload(Media $media): array
    {
        return [
            'id' => $media->id,
            'name' => EcDocumentLibrary::isEc($media) ? EcDocumentLibrary::woName($media) : $media->name,
            'file_name' => EcDocumentLibrary::woFilename($media),
            'mime_type' => $media->mime_type,
            'size' => $media->size,
            'collection' => $media->collection_name,
            'thumb_url' => route('api.mobile.media.thumb', $media),
            'url' => route('api.mobile.media.file', $media),
            'created_at' => optional($media->created_at)?->toIso8601String(),
        ];
    }

    protected function mediaGroups(): array
    {
        $groups = config('workorder_media.groups', ['photos' => 'Photos']);

        return is_array($groups) && $groups !== [] ? $groups : ['photos' => 'Photos'];
    }

    protected function parseProfileBirthday(?string $value): ?string
    {
        $raw = trim((string) $value);
        if ($raw === '') {
            return null;
        }

        try {
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw)) {
                $date = Carbon::createFromFormat('Y-m-d', $raw);
            } elseif (preg_match('/^\d{2}[\/.][a-z]{3}[\/.]\d{4}$/i', $raw)) {
                $raw = str_replace('.', '/', $raw);
                $normalized = preg_replace_callback(
                    '/\/(\w{3})\//',
                    static fn (array $m): string => '/' . ucfirst(strtolower((string) $m[1])) . '/',
                    $raw
                );
                $date = Carbon::createFromFormat('d/M/Y', (string) $normalized);
            } else {
                throw ValidationException::withMessages([
                    'birthday' => 'Birthday format must be YYYY-MM-DD or dd/mmm/yyyy.',
                ]);
            }
        } catch (\Throwable $e) {
            if ($e instanceof ValidationException) {
                throw $e;
            }

            throw ValidationException::withMessages([
                'birthday' => 'Invalid birthday date.',
            ]);
        }

        if ($date->startOfDay()->gt(now()->startOfDay())) {
            throw ValidationException::withMessages([
                'birthday' => 'Birthday cannot be later than today.',
            ]);
        }

        return $date->format('Y-m-d');
    }

    protected function removeSpaces(?string $value): ?string
    {
        return $value === null ? null : str_replace(' ', '', $value);
    }

    protected function navigationPayload(User $user): array
    {
        $workorderDetailMenu = [
            ['key' => 'workorder', 'label' => 'Workorder', 'screen' => 'workorder_detail'],
        ];
        if (! $user->roleIs('Shipping')) {
            $workorderDetailMenu[] = ['key' => 'tasks', 'label' => 'Tasks', 'screen' => 'workorder_tasks'];
            $workorderDetailMenu[] = ['key' => 'parts', 'label' => 'Parts', 'screen' => 'workorder_parts'];
            $workorderDetailMenu[] = ['key' => 'process', 'label' => 'Process', 'screen' => 'workorder_process'];
        }

        return [
            'top_menu' => $this->topMenuForMode($user, 'workorders'),
            'top_menu_modes' => [
                'workorders' => $this->topMenuForMode($user, 'workorders'),
                'paint' => $this->topMenuForMode($user, 'paint'),
                'machining' => $this->topMenuForMode($user, 'machining'),
            ],
            'workorder_detail_menu' => $workorderDetailMenu,
            'available_sections' => $this->availableSectionsPayload($user),
        ];
    }

    protected function screenCatalogPayload(User $user): array
    {
        return [
            'splash' => [
                'theme' => 'dark',
                'logo_favicon_url' => asset('img/favicon.webp'),
            ],
            'login' => [
                'title' => 'Login',
                'fields' => ['email', 'password'],
            ],
            'workorders' => [
                'filters' => ['search', 'all', 'done', 'draft'],
            ],
            'materials' => [
                'enabled' => ! $user->roleIs('Shipping'),
                'editable_fields' => $this->reviewAccess()->isReviewUser($user) ? [] : ['description'],
                'search_min_length' => 2,
            ],
            'draft_create' => [
                'enabled' => $this->canCreateDraft($user),
                'box_statuses' => [
                    ['key' => 'ok', 'label' => 'OK'],
                    ['key' => 'easy', 'label' => 'Easy repair'],
                    ['key' => 'medium', 'label' => 'Medium repair'],
                    ['key' => 'hard', 'label' => 'Hard repair'],
                    ['key' => 'replace', 'label' => 'Replace'],
                ],
                'visible_flags' => [
                    'external_damage',
                    'nameplate_missing',
                ],
                'supported_api_flags' => [
                    'external_damage',
                    'received_disassembly',
                    'disassembly_upon_arrival',
                    'nameplate_missing',
                    'extra_parts',
                ],
                'pending_unit_quick_fields' => ['part_number'],
                'box_notes_max_length' => 1000,
            ],
            'workorder_parts' => [
                'component_create_fields' => ['ipl_num', 'part_number', 'name', 'is_bush', 'log_card', 'bush_ipl_num', 'photo'],
                'component_edit_fields' => ['name', 'ipl_num', 'part_number', 'eff_code', 'is_bush', 'log_card', 'bush_ipl_num'],
            ],
            'paint_workorders' => [
                'enabled' => $user->roleIs(['Paint', 'Admin', 'Manager']),
                'supports_owner_message' => true,
                'supports_hide_closed' => true,
            ],
            'machining_workorders' => [
                'enabled' => $user->roleIs(['Machining', 'Admin', 'Manager']),
                'supports_my_wo_toggle' => true,
                'supports_hide_closed' => true,
            ],
        ];
    }

    protected function availableMenuModes(User $user): array
    {
        $modes = ['workorders'];
        if ($user->roleIs(['Paint', 'Admin', 'Manager'])) {
            $modes[] = 'paint';
        }
        if ($user->roleIs(['Machining', 'Admin', 'Manager'])) {
            $modes[] = 'machining';
        }

        return $modes;
    }

    protected function topMenuForMode(User $user, string $mode): array
    {
        if ($mode === 'paint') {
            return [
                ['key' => 'wo', 'label' => 'WO', 'screen' => 'paint_workorders'],
                ['key' => 'lost', 'label' => 'Lost', 'screen' => 'paint_lost'],
                ['key' => 'profile', 'label' => 'Profile', 'screen' => 'profile'],
                ['key' => 'logout', 'label' => 'Logout', 'action' => 'logout'],
            ];
        }

        if ($mode === 'machining') {
            return [
                ['key' => 'wo', 'label' => 'WO', 'screen' => 'machining_workorders'],
                ['key' => 'my_wo', 'label' => 'My WO', 'control' => 'toggle'],
                ['key' => 'profile', 'label' => 'Profile', 'screen' => 'profile'],
                ['key' => 'logout', 'label' => 'Logout', 'action' => 'logout'],
            ];
        }

        $topMenu = [
            ['key' => 'wo', 'label' => 'WO', 'screen' => 'workorders'],
        ];
        if (! $user->roleIs('Shipping')) {
            $topMenu[] = ['key' => 'material', 'label' => 'Material', 'screen' => 'materials'];
            $topMenu[] = ['key' => 'profile', 'label' => 'Profile', 'screen' => 'profile'];
        }
        if ($this->canCreateDraft($user)) {
            $topMenu[] = ['key' => 'create_draft', 'label' => 'Create Draft', 'screen' => 'draft_create'];
        }
        $topMenu[] = ['key' => 'logout', 'label' => 'Logout', 'action' => 'logout'];

        return $topMenu;
    }

    protected function availableSectionsPayload(User $user): array
    {
        $sections = [
            ['key' => 'workorders', 'enabled' => true],
            ['key' => 'materials', 'enabled' => ! $user->roleIs('Shipping')],
            ['key' => 'draft_create', 'enabled' => $this->canCreateDraft($user)],
            ['key' => 'paint', 'enabled' => $user->roleIs(['Paint', 'Admin', 'Manager'])],
            ['key' => 'machining', 'enabled' => $user->roleIs(['Machining', 'Admin', 'Manager'])],
            ['key' => 'profile', 'enabled' => ! $user->roleIs('Shipping') || $user->roleIs(['Paint', 'Machining'])],
        ];

        return array_values(array_filter($sections, static fn (array $section): bool => $section['enabled']));
    }

    protected function paintRowPayload(object $row): array
    {
        $workorder = $row->workorder;
        $editTp = $row->edit_paint_process ?? null;
        $lineStart = $editTp?->date_start ?? $row->date_start;
        $lineFinish = $editTp?->date_finish ?? $row->date_finish;
        $queuePosition = $workorder->paint_queue_order !== null ? (int) ($row->paint_queue_position ?? 0) : null;
        $isMaster = (bool) ($row->is_queue_master ?? false);

        return [
            'workorder' => $this->workorderMiniPayload($workorder),
            'detail_label' => $row->detail_label ?? '—',
            'is_queue_master' => $isMaster,
            'queue_position' => $queuePosition,
            'queue_display' => $queuePosition !== null && $isMaster ? str_pad((string) $queuePosition, 2, '0', STR_PAD_LEFT) : ($queuePosition !== null ? '' : '—'),
            'owner' => $isMaster && $workorder->user ? ['id' => $workorder->user->id, 'name' => $workorder->user->selection_name] : null,
            'start_date' => optional($lineStart)?->format('Y-m-d'),
            'finish_date' => optional($lineFinish)?->format('Y-m-d'),
            'editable_process_id' => $editTp instanceof TdrProcess ? $editTp->id : null,
            'closed' => self::mobileMachiningDatePresent($lineStart) && self::mobileMachiningDatePresent($lineFinish),
        ];
    }

    protected function paintLostPayload(Paint $paint): array
    {
        return [
            'id' => $paint->id,
            'part_number' => $paint->part_number,
            'serial_number' => $paint->serial_number,
            'comment' => $paint->comment,
            'owner' => $paint->user ? ['id' => $paint->user->id, 'name' => $paint->user->selection_name] : null,
            'photo' => $this->firstMediaPayload($paint->getMedia('lost')),
        ];
    }

    protected function machiningDetailItemPayload(object $item, User $user, array $machinistNames): array
    {
        if (($item->kind ?? '') === 'step_group') {
            return [
                'kind' => 'step_group',
                'detail_name' => $item->detail_name,
                'detail_label' => $item->detail_label,
                'detail_serial' => $item->detail_serial,
                'date_parent' => optional($item->date_parent?->date_start)?->format('Y-m-d'),
                'processes_label' => $item->processes_label ?? '',
                'steps' => $item->steps->map(fn (object $stepItem) => $this->machiningDetailItemPayload($stepItem, $user, $machinistNames))->values(),
            ];
        }

        if (($item->kind ?? '') === 'pending_steps') {
            return [
                'kind' => 'pending_steps',
                'detail_name' => $item->detail_name,
                'detail_label' => $item->detail_label,
                'detail_serial' => $item->detail_serial,
                'date_parent' => optional($item->date_parent?->date_start)?->format('Y-m-d'),
                'processes_label' => $item->processes_label ?? '',
            ];
        }

        $step = $item->step;
        $displayMachinistId = (int) ($item->display_machinist_user_id ?? $step->machinist_user_id ?? 0);
        return [
            'kind' => 'step',
            'detail_name' => $item->detail_name,
            'detail_label' => $item->detail_label,
            'detail_serial' => $item->detail_serial,
            'date_parent' => optional($item->date_parent?->date_start)?->format('Y-m-d'),
            'processes_label' => $item->processes_label ?? '',
            'step' => $this->machiningStepPayload($step),
            'effective_step_start' => optional($item->effective_step_start ?? null)?->format('Y-m-d'),
            'display_machinist' => $displayMachinistId > 0 ? [
                'id' => $displayMachinistId,
                'name' => $machinistNames[$displayMachinistId] ?? ('user #' . $displayMachinistId),
            ] : null,
            'can_edit' => (int) ($step->machinist_user_id ?? 0) === (int) $user->id,
        ];
    }

    protected function machiningStepPayload(MachiningWorkStep $step): array
    {
        return [
            'id' => $step->id,
            'step_index' => (int) $step->step_index,
            'machinist_user_id' => $step->machinist_user_id ? (int) $step->machinist_user_id : null,
            'date_start' => optional($step->date_start)?->format('Y-m-d'),
            'date_finish' => optional($step->date_finish)?->format('Y-m-d'),
            'description' => $step->description,
        ];
    }

    protected function mobileMachiningRelations(): array
    {
        return [
            'unit' => function ($q) {
                $q->select('id', 'part_number', 'name', 'manual_id')
                    ->with(['manual.plane:id,type']);
            },
            'tdrs' => function ($q) {
                $q->with([
                    'component:id,part_number,name,ipl_num',
                    'tdrProcesses.processName',
                    'tdrProcesses.machiningWorkSteps.machinist:id,name,selection_name_order',
                ]);
            },
            'woBushingProcesses' => function ($q) {
                $q->with([
                    'line.component',
                    'process.process_name',
                    'batch.machiningWorkSteps.machinist:id,name,selection_name_order',
                    'machiningWorkSteps.machinist:id,name,selection_name_order',
                ]);
            },
        ];
    }

    protected function mobileMachiningWorkordersQuery()
    {
        return Workorder::query()
            ->whereNull('done_at')
            ->whereMachiningHasDateSent()
            ->with(array_merge([
                'user:id,name,selection_name_order',
                'customer:id,name',
            ], $this->mobileMachiningRelations()))
            ->orderByRaw('CASE WHEN machining_queue_order IS NULL THEN 1 ELSE 0 END ASC')
            ->orderBy('machining_queue_order', 'asc')
            ->orderBy('number', 'asc');
    }

    protected function buildMobileMachiningFilteredRows(Collection $workorders, ?User $user = null, bool $onlyMyMachiningSteps = false): Collection
    {
        $user = $user ?? auth()->user();
        $rows = app(MachiningListingRowsBuilder::class)->build($workorders);
        $uid = (int) ($user?->id ?? 0);

        if ($onlyMyMachiningSteps && $uid > 0) {
            $rows = $rows->filter(static fn (object $row) => self::mobileMachiningRowHasAssignedStepForUser($row, $uid));
        }

        return $rows->values();
    }

    protected function aggregateMobileMachiningWorkorderList(Collection $rows): Collection
    {
        $seen = [];
        $woList = collect();
        foreach ($rows as $row) {
            $wid = (int) $row->workorder->id;
            if (isset($seen[$wid])) {
                continue;
            }
            $seen[$wid] = true;
            $wo = $row->workorder;
            $rowHasDateFinish = self::mobileMachiningDatePresent($row->date_finish ?? null);
            $showQueueNum = $wo->machining_queue_order !== null && ! $rowHasDateFinish;
            $qPos = (int) ($row->machining_queue_position ?? 0);
            $queueCellText = ($showQueueNum && $qPos > 0) ? str_pad((string) $qPos, 2, '0', STR_PAD_LEFT) : '—';
            $queueSort = ($showQueueNum && $qPos > 0) ? $qPos : PHP_INT_MAX;
            $woList->push((object) [
                'workorder' => $wo,
                'queue_display' => $queueCellText,
                'queue_sort' => $queueSort,
            ]);
        }

        return $woList->sort(function ($a, $b) {
            if ($a->queue_sort !== $b->queue_sort) {
                return $a->queue_sort <=> $b->queue_sort;
            }

            return (int) $a->workorder->number <=> (int) $b->workorder->number;
        })->values();
    }

    protected function mobileMachiningWorkorderContextCore(Workorder $workorder, User $user, bool $onlyMine = false): ?array
    {
        $rows = $this->buildMobileMachiningFilteredRows(collect([$workorder]), $user, false)->values();
        if ($rows->isEmpty()) {
            return null;
        }

        $uid = (int) ($user->id ?? 0);
        if ($onlyMine && $uid > 0) {
            $rows = $rows
                ->filter(static fn (object $row) => self::mobileMachiningRowHasAssignedStepForUser($row, $uid))
                ->values();
            if ($rows->isEmpty()) {
                return null;
            }
        }

        $restrictStepsToMachinistId = ($onlyMine && $uid > 0) ? $uid : null;
        $detailItems = $this->buildMobileMachiningWorkorderDetailItems($rows, $restrictStepsToMachinistId);
        if ($detailItems->isEmpty()) {
            return null;
        }

        $machiningProcessCatalog = $this->mobileMachiningProcessCatalogForWorkorder($workorder);
        foreach ($detailItems as $item) {
            if (($item->kind ?? '') === 'pending_steps') {
                $item->processes_label = self::mobileMachiningProcessesLabelForRow($item->row, $machiningProcessCatalog);
                continue;
            }
            if (($item->kind ?? '') === 'step') {
                $item->processes_label = self::mobileMachiningProcessesLabelForRow($item->row, $machiningProcessCatalog);
            }
        }

        return [
            'workorder' => $workorder,
            'detailItems' => $this->groupMobileMachiningWorkorderDetailItems($detailItems),
        ];
    }

    protected function buildMobileMachiningWorkorderDetailItems(Collection $rows, ?int $restrictStepsToMachinistId = null): Collection
    {
        $items = collect();
        foreach ($rows as $row) {
            $allStepsFull = self::mobileMachiningStepsForRowUserAssignment($row)->sortBy('step_index')->values();
            $allSteps = $allStepsFull;
            if ($restrictStepsToMachinistId !== null && $restrictStepsToMachinistId > 0) {
                $allSteps = $allStepsFull
                    ->filter(static fn ($s) => (int) ($s->machinist_user_id ?? 0) === $restrictStepsToMachinistId)
                    ->values();
            }

            if ($allSteps->isEmpty()) {
                continue;
            }

            $fallbackMachinistId = (int) ($allStepsFull->first(static fn ($x) => (int) ($x->machinist_user_id ?? 0) > 0)?->machinist_user_id ?? 0);
            $parentForChain = $row->edit_machining_process ?? $row->bushing_batch ?? $row->bushing_process ?? null;
            $parentSendStart = $parentForChain?->date_start;
            $effectiveStartByStepIndex = [];
            $prevFinishForChain = null;
            foreach ($allStepsFull as $chainStep) {
                $idx = (int) $chainStep->step_index;
                $effectiveStartByStepIndex[$idx] = $idx === 1 ? ($chainStep->date_start ?? $parentSendStart) : $prevFinishForChain;
                $prevFinishForChain = $chainStep->date_finish;
            }

            foreach ($allSteps as $step) {
                $assignedId = (int) ($step->machinist_user_id ?? 0);
                $displayMachinistId = $assignedId > 0 ? $assignedId : ($fallbackMachinistId > 0 ? $fallbackMachinistId : 0);
                [$detailName, $detailLabel] = self::mobileMachiningStepDetailLabels($step, $row);
                $stepIndex = (int) $step->step_index;
                $items->push((object) [
                    'kind' => 'step',
                    'step' => $step,
                    'row' => $row,
                    'detail_name' => $detailName,
                    'detail_label' => $detailLabel,
                    'detail_serial' => self::mobileMachiningStepDetailSerial($step, $row),
                    'date_parent' => self::machiningStepDateParent($step),
                    'effective_step_start' => $effectiveStartByStepIndex[$stepIndex] ?? null,
                    'display_machinist_user_id' => $displayMachinistId > 0 ? $displayMachinistId : null,
                ]);
            }
        }

        return $items;
    }

    protected function mobileMachiningProcessCatalogForWorkorder(Workorder $workorder): array
    {
        $machiningBoardPnIds = ProcessName::machiningMachiningEcMergeProcessNameIds();
        if ($machiningBoardPnIds === []) {
            return [];
        }

        $ids = [];
        foreach ($workorder->tdrs as $tdr) {
            foreach ($tdr->tdrProcesses as $tp) {
                if (! in_array((int) ($tp->process_names_id ?? 0), $machiningBoardPnIds, true)) {
                    continue;
                }
                foreach (TdrProcess::normalizeStoredProcessIds($tp->processes) as $pid) {
                    if ($pid > 0) {
                        $ids[$pid] = true;
                    }
                }
            }
        }

        if ($ids === []) {
            return [];
        }

        return Process::query()
            ->whereIn('id', array_keys($ids))
            ->whereIn('process_names_id', $machiningBoardPnIds)
            ->select(['id', 'process'])
            ->get()
            ->keyBy(static fn (Process $p): int => (int) $p->id)
            ->all();
    }

    private static function mobileMachiningProcessesLabelForRow(object $row, array $machiningCatalog): string
    {
        $tp = $row->edit_machining_process ?? null;
        if ($tp instanceof TdrProcess) {
            $parts = [];
            foreach (TdrProcess::normalizeStoredProcessIds($tp->processes) as $id) {
                $pr = $machiningCatalog[$id] ?? null;
                if ($pr !== null && trim((string) ($pr->process ?? '')) !== '') {
                    $parts[] = trim((string) $pr->process);
                }
            }

            return implode(' · ', $parts);
        }

        return '';
    }

    private static function mobileMachiningStepGroupId(object $item): ?string
    {
        if (($item->kind ?? '') !== 'step' || ! isset($item->row)) {
            return null;
        }
        $row = $item->row;
        $woId = (int) ($row->workorder->id ?? 0);
        if ($row->edit_machining_process ?? null) {
            return $woId . ':tp:' . (int) $row->edit_machining_process->id;
        }
        if ($row->bushing_batch ?? null) {
            return $woId . ':bb:' . (int) $row->bushing_batch->id;
        }
        if ($row->bushing_process ?? null) {
            return $woId . ':bp:' . (int) $row->bushing_process->id;
        }

        return null;
    }

    protected function groupMobileMachiningWorkorderDetailItems(Collection $items): Collection
    {
        $out = collect();
        $buffer = [];
        $bufferGroup = null;

        foreach ($items as $item) {
            $gk = self::mobileMachiningStepGroupId($item);
            if ($gk === null) {
                $this->flushMobileMachiningStepGroupBuffer($buffer, $out);
                $buffer = [];
                $bufferGroup = null;
                $out->push($item);
                continue;
            }
            if ($bufferGroup !== null && $gk !== $bufferGroup) {
                $this->flushMobileMachiningStepGroupBuffer($buffer, $out);
                $buffer = [];
            }
            $bufferGroup = $gk;
            $buffer[] = $item;
        }
        $this->flushMobileMachiningStepGroupBuffer($buffer, $out);

        return $out;
    }

    protected function flushMobileMachiningStepGroupBuffer(array $buffer, Collection $out): void
    {
        if ($buffer === []) {
            return;
        }
        if (count($buffer) === 1) {
            $out->push($buffer[0]);
            return;
        }
        $first = $buffer[0];
        $out->push((object) [
            'kind' => 'step_group',
            'steps' => collect($buffer),
            'row' => $first->row,
            'detail_name' => $first->detail_name,
            'detail_label' => $first->detail_label,
            'detail_serial' => $first->detail_serial,
            'date_parent' => $first->date_parent,
            'processes_label' => $first->processes_label ?? '',
        ]);
    }

    private static function mobileMachiningDatePresent(mixed $d): bool
    {
        if ($d === null) {
            return false;
        }
        if ($d instanceof \DateTimeInterface) {
            return true;
        }

        return trim((string) $d) !== '';
    }

    private static function mobileMachiningRowHasAssignedStepForUser(object $row, int $userId): bool
    {
        foreach (self::mobileMachiningStepsForRowUserAssignment($row) as $step) {
            if ((int) ($step->machinist_user_id ?? 0) === $userId) {
                return true;
            }
        }

        return false;
    }

    private static function mobileMachiningStepsForRow(object $row): Collection
    {
        $parent = $row->edit_machining_process ?? $row->bushing_batch ?? $row->bushing_process ?? null;
        if ($parent === null) {
            return collect();
        }
        if ($parent instanceof TdrProcess || $parent instanceof WoBushingBatch || $parent instanceof WoBushingProcess) {
            $parent->loadMissing('machiningWorkSteps');
            return $parent->machiningWorkSteps->values();
        }

        return collect();
    }

    private static function mobileMachiningStepsForRowUserAssignment(object $row): Collection
    {
        if (! empty($row->bushing_batch) && empty($row->bushing_process)) {
            return self::mobileMachiningStepsForBushingBatch($row->bushing_batch);
        }

        return self::mobileMachiningStepsForRow($row);
    }

    private static function mobileMachiningStepDetailSerial(MachiningWorkStep $step, object $row): string
    {
        if (! $step->tdr_process_id) {
            return '';
        }
        $tpid = (int) $step->tdr_process_id;
        $embTp = $row->edit_machining_process ?? null;
        $tdr = $embTp !== null && (int) $embTp->id === $tpid ? $embTp->loadMissing('tdr')->tdr : TdrProcess::query()->with(['tdr'])->find($tpid)?->tdr;
        if ($tdr === null) {
            return '';
        }
        foreach (['serial_number', 'assy_serial_number'] as $attr) {
            $v = trim((string) ($tdr->{$attr} ?? ''));
            if ($v !== '') {
                return $v;
            }
        }

        return '';
    }

    private static function mobileMachiningStepDetailLabels(MachiningWorkStep $step, object $fallbackRow): array
    {
        if ($step->tdr_process_id) {
            $tp = TdrProcess::query()->with(['tdr.component'])->find($step->tdr_process_id);
            if ($tp) {
                $c = $tp->tdr?->component;
                return [trim((string) ($c?->name ?? '')) ?: '—', trim((string) ($c?->part_number ?? ''))];
            }
        }
        if ($step->wo_bushing_process_id) {
            $wp = WoBushingProcess::query()->with(['line.component'])->find($step->wo_bushing_process_id);
            if ($wp) {
                $c = $wp->line?->component;
                return [trim((string) ($c?->name ?? '')) ?: 'Bushing', trim((string) ($c?->part_number ?? ''))];
            }
        }
        if ($step->wo_bushing_batch_id) {
            return ['Bushing · Batch', self::mobileMachiningBatchPartNumbersLabel((int) $step->wo_bushing_batch_id)];
        }

        return [(string) ($fallbackRow->detail_name ?? '—'), (string) ($fallbackRow->detail_label ?? '')];
    }

    private static function machiningStepDateParent(MachiningWorkStep $step): TdrProcess|WoBushingBatch|WoBushingProcess|null
    {
        if ($step->tdr_process_id) {
            return TdrProcess::query()->find($step->tdr_process_id);
        }
        if ($step->wo_bushing_batch_id) {
            return WoBushingBatch::query()->find($step->wo_bushing_batch_id);
        }
        if ($step->wo_bushing_process_id) {
            return WoBushingProcess::query()->find($step->wo_bushing_process_id);
        }

        return null;
    }

    private static function mobileMachiningBatchPartNumbersLabel(int $batchId): string
    {
        $batch = WoBushingBatch::query()->find($batchId);
        if ($batch === null) {
            return '—';
        }
        $batch->loadMissing(['woBushingProcesses.line.component']);
        $pns = $batch->woBushingProcesses
            ->map(static fn (WoBushingProcess $wp) => trim((string) ($wp->line?->component?->part_number ?? '')))
            ->filter()
            ->unique()
            ->values();

        return $pns->isNotEmpty() ? $pns->implode(', ') : '—';
    }

    private static function mobileMachiningStepsForBushingBatch(WoBushingBatch $batch): Collection
    {
        $batch->loadMissing(['machiningWorkSteps', 'woBushingProcesses.machiningWorkSteps']);
        $merged = $batch->machiningWorkSteps->values();
        foreach ($batch->woBushingProcesses as $proc) {
            $proc->loadMissing('machiningWorkSteps');
            $merged = $merged->concat($proc->machiningWorkSteps);
        }

        return $merged->unique('id')->values();
    }

    protected function workorderMediaCount(Workorder $workorder, string $collection, ?string $mimePrefix = null): int
    {
        if ($collection === 'pdfs') return app(EcDocumentLibrary::class)->pdfs($workorder)->count();
        $query = $workorder->media()->where('collection_name', $collection);
        if ($mimePrefix !== null) {
            $query->where('mime_type', 'like', $mimePrefix . '%');
        }

        return (int) $query->count();
    }

    protected function buildMachiningWorkorderDocPdfBinary(string $raw, string $mime): string
    {
        $normalized = $this->normalizeMachiningDocImageForPdf($raw, $mime);
        $embed = $normalized ?? ['data' => $raw, 'mime' => $mime];
        $data = $embed['data'];
        $mimeOut = (string) $embed['mime'];

        $info = @getimagesizefromstring($data);
        if ($info === false || ($info[0] ?? 0) < 1 || ($info[1] ?? 0) < 1) {
            throw new \RuntimeException('Invalid image dimensions.');
        }

        $wPx = (int) $info[0];
        $hPx = (int) $info[1];
        $imgRatio = $wPx / $hPx;
        $marginMm = 5.0;
        $paperWmm = 8.5 * 25.4;
        $paperHmm = 11.0 * 25.4;
        $maxInnerW = $paperWmm - 2 * $marginMm;
        $maxInnerH = $paperHmm - 2 * $marginMm;
        $boxRatio = $maxInnerW / $maxInnerH;

        if ($imgRatio > $boxRatio) {
            $dispWmm = $maxInnerW;
            $dispHmm = $maxInnerW / $imgRatio;
        } else {
            $dispHmm = $maxInnerH;
            $dispWmm = $maxInnerH * $imgRatio;
        }

        $pageWmm = $dispWmm + 2 * $marginMm;
        $pageHmm = $dispHmm + 2 * $marginMm;
        $mm2pt = static fn (float $mm): float => $mm * 72 / 25.4;
        $pageWpt = $mm2pt($pageWmm);
        $pageHpt = $mm2pt($pageHmm);
        $src = 'data:' . $mimeOut . ';base64,' . base64_encode($data);
        $html = '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">'
            . '<style>@page{margin:0;}html,body{margin:0;padding:0;}'
            . 'body{padding:' . $marginMm . 'mm;box-sizing:border-box;}'
            . 'img{display:block;margin:0;padding:0;width:' . $dispWmm . 'mm;height:' . $dispHmm . 'mm;}'
            . '</style></head><body><img src="'
            . htmlspecialchars($src, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
            . '" alt=""></body></html>';

        return Pdf::loadHTML($html)
            ->setPaper([0.0, 0.0, $pageWpt, $pageHpt])
            ->output();
    }

    protected function normalizeMachiningDocImageForPdf(string $raw, string $mime): ?array
    {
        if (! function_exists('imagecreatefromstring')) {
            return null;
        }

        $im = @imagecreatefromstring($raw);
        if ($im === false) {
            return null;
        }

        if (function_exists('exif_read_data') && str_contains(strtolower($mime), 'jpeg')) {
            $tmp = tempnam(sys_get_temp_dir(), 'mdoc');
            if ($tmp !== false) {
                file_put_contents($tmp, $raw);
                $exif = @exif_read_data($tmp);
                @unlink($tmp);
                if (is_array($exif) && ! empty($exif['Orientation'])) {
                    $fixed = $this->applyExifOrientationToGdImage($im, (int) $exif['Orientation']);
                    if ($fixed !== false) {
                        imagedestroy($im);
                        $im = $fixed;
                    }
                }
            }
        }

        if (function_exists('imageistruecolor') && ! imageistruecolor($im)) {
            $w = imagesx($im);
            $h = imagesy($im);
            $tc = imagecreatetruecolor($w, $h);
            if ($tc !== false) {
                $white = imagecolorallocate($tc, 255, 255, 255);
                imagefill($tc, 0, 0, $white);
                imagecopy($tc, $im, 0, 0, 0, 0, $w, $h);
                imagedestroy($im);
                $im = $tc;
            }
        }

        ob_start();
        imagejpeg($im, null, 92);
        $out = (string) ob_get_clean();
        imagedestroy($im);

        if ($out === '') {
            return null;
        }

        return ['data' => $out, 'mime' => 'image/jpeg'];
    }

    protected function applyExifOrientationToGdImage($im, int $orientation)
    {
        $rot = null;
        $flipH = false;
        $flipV = false;
        switch ($orientation) {
            case 2: $flipH = true; break;
            case 3: $rot = 180; break;
            case 4: $flipV = true; break;
            case 5: $flipH = true; $rot = 270; break;
            case 6: $rot = 270; break;
            case 7: $flipH = true; $rot = 90; break;
            case 8: $rot = 90; break;
            default: return $im;
        }
        if ($flipH && function_exists('imageflip')) {
            imageflip($im, IMG_FLIP_HORIZONTAL);
        }
        if ($flipV && function_exists('imageflip')) {
            imageflip($im, IMG_FLIP_VERTICAL);
        }
        if ($rot !== null) {
            $bg = imagecolorallocatealpha($im, 255, 255, 255, 127);
            $turned = imagerotate($im, $rot, $bg !== false ? $bg : 0);
            if ($turned === false) {
                return false;
            }
            imagedestroy($im);
            return $turned;
        }

        return $im;
    }

    protected function ok($data = [], array $meta = [], ?string $message = null, int $status = 200): JsonResponse
    {
        return response()->json([
            'ok' => true,
            'data' => $data,
            'meta' => (object) $meta,
            'message' => $message,
        ], $status);
    }

    protected function fail(string $message, int $status = 400, array $errors = []): JsonResponse
    {
        return response()->json([
            'ok' => false,
            'message' => $message,
            'errors' => (object) $errors,
        ], $status);
    }
}
