<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ProjectSetting;
use App\Models\Role;
use App\Models\User;
use App\Models\UserFeatureAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class AccessController extends Controller
{
    private const TRAINING_FLAGS = [
        'trainings.sca' => 'can_sign_certificates',
        'trainings.manage_approved' => 'can_manage_approved_trainings',
    ];

    public function index(): View
    {
        $features = $this->managedFeatures();
        $featureKeys = array_keys($features);

        $accessRecords = UserFeatureAccess::query()
            ->with(['user.role', 'grantedBy'])
            ->whereIn('feature_key', $featureKeys)
            ->get()
            ->filter(fn (UserFeatureAccess $access): bool => isset($features[$access->feature_key]['roles_setting']) || ! $access->user?->isSystemAdmin())
            ->sortBy([
                fn (UserFeatureAccess $left, UserFeatureAccess $right) => strcmp($left->feature_key, $right->feature_key),
                fn (UserFeatureAccess $left, UserFeatureAccess $right) => strcmp(
                    strtolower((string) ($left->user?->name ?? '')),
                    strtolower((string) ($right->user?->name ?? ''))
                ),
            ])
            ->groupBy('feature_key');

        foreach (self::TRAINING_FLAGS as $key => $column) {
            $accessRecords->put($key, User::with('role')->where($column, true)->orderBy('name')->get()
                ->map(fn (User $user) => (object) [
                    'user' => $user, 'user_id' => $user->id, 'created_at' => null, 'grantedBy' => null,
                    'remove_url' => route('admin.access.training-flag.destroy', ['feature' => $key, 'user' => $user->id]),
                ]));
        }

        return view('admin.access.index', [
            'features' => $features,
            'showCheckEcInMenu' => ProjectSetting::showsCheckEcInMenu(),
            'featureGroups' => collect($features)->groupBy('group', preserveKeys: true),
            'roles' => Role::query()
                ->orderBy('name')
                ->get(['id', 'name']),
            'allowedRoleIdsByFeature' => collect($features)->filter(fn (array $feature) => isset($feature['roles_setting']))
                ->map(fn (array $feature) => ProjectSetting::featureRoleIds($feature['roles_setting'])),
            'users' => User::query()
                ->with('role')
                ->orderBy('name')
                ->orderBy('email')
                ->get()
                ->sortBy(fn (User $user) => mb_strtolower($user->selection_name))
                ->values(),
            'accessRecords' => $accessRecords,
            'assignedUserIdsByFeature' => $accessRecords
                ->map(fn ($records) => $records->pluck('user_id')->map(fn ($id) => (int) $id)->all())
                ->all(),
        ]);
    }

    public function updateEcMenu(Request $request): RedirectResponse
    {
        $request->validate(['show' => ['required', 'boolean']]);
        ProjectSetting::setBoolean(ProjectSetting::EC_SHOW_CHECK_IN_MENU, $request->boolean('show'));

        return redirect()->route('admin.access.index')
            ->with('active_access_feature', 'ec')
            ->with('success', 'EC menu visibility saved.');
    }

    public function store(Request $request): RedirectResponse
    {
        $features = $this->managedFeatures();

        $data = $request->validate([
            'feature_key' => ['required', 'string', Rule::in(array_keys($features))],
            'user_ids' => ['required', 'array', 'min:1'],
            'user_ids.*' => ['integer', 'distinct', Rule::exists('users', 'id')->whereNull('deleted_at')],
        ]);

        $userIds = collect($data['user_ids'])
            ->map(fn ($userId): int => (int) $userId)
            ->unique();

        if (isset(self::TRAINING_FLAGS[$data['feature_key']])) {
            \Illuminate\Support\Facades\DB::transaction(function () use ($userIds, $data) {
                foreach (User::whereIn('id', $userIds)->get() as $user) {
                    $user->update([self::TRAINING_FLAGS[$data['feature_key']] => true]);
                }
            });
            return redirect()->route('admin.access.index')
                ->with('active_access_feature', $data['feature_key'])
                ->with('success', 'Access saved.');
        }

        $assignableUserIds = User::query()
            ->with('role')
            ->whereIn('id', $userIds->all())
            ->get()
            ->reject(fn (User $user): bool => ! isset($features[$data['feature_key']]['roles_setting']) && $user->isSystemAdmin())
            ->pluck('id')
            ->map(fn ($userId): int => (int) $userId)
            ->values();

        $granted = $assignableUserIds
            ->map(function (int $userId) use ($data, $request): UserFeatureAccess {
                return UserFeatureAccess::query()->firstOrCreate(
                    [
                        'feature_key' => $data['feature_key'],
                        'user_id' => $userId,
                    ],
                    [
                        'granted_by_user_id' => $request->user()?->id,
                    ]
                );
            });

        return redirect()
            ->route('admin.access.index')
            ->with('active_access_feature', $data['feature_key'])
            ->with('success', $granted->count() === 1 ? 'Access saved.' : 'Access saved for '.$granted->count().' users.');
    }

    public function destroy(UserFeatureAccess $access): RedirectResponse
    {
        abort_unless($this->isManagedFeature($access->feature_key), 404);

        $access->delete();

        return redirect()
            ->route('admin.access.index')
            ->with('active_access_feature', $access->feature_key)
            ->with('success', 'Access removed.');
    }

    public function updateRoles(Request $request, string $feature): RedirectResponse
    {
        $setting = $this->managedFeatures()[$feature]['roles_setting'] ?? null;
        abort_unless($setting, 404);

        $data = $request->validate([
            'save_roles' => ['required', 'accepted'],
            'role_ids' => ['sometimes', 'array'],
            'role_ids.*' => ['integer', 'distinct', Rule::exists('roles', 'id')],
        ]);
        $roleIds = array_map('intval', array_values($data['role_ids'] ?? []));
        sort($roleIds);
        ProjectSetting::query()->upsert([
            ['key' => $setting, 'value' => json_encode(['role_ids' => $roleIds], JSON_THROW_ON_ERROR)],
        ], ['key'], ['value']);

        return redirect()->route('admin.access.index')
            ->with('active_access_feature', $feature)
            ->with('success', 'Allowed roles saved.');
    }

    private function managedFeatures(): array
    {
        $features = collect(config('features', []))
            ->filter(fn (array $definition): bool => (bool) ($definition['managed'] ?? false))
            ->map(function (array $definition, string $key): array {
                return [
                    'key' => $key,
                    'label' => $definition['label'] ?? Str::headline($key),
                    'group' => $definition['group'] ?? 'Other',
                    'dom_id' => 'access-feature-'.Str::slug(str_replace('.', '-', $key)),
                    'roles_setting' => $definition['roles_setting'] ?? null,
                ];
            })
            ->all();
        foreach (['trainings.sca' => 'SCA (training qualification)', 'trainings.manage_approved' => 'Manage approved trainings'] as $key => $label) {
            $features[$key] = ['key' => $key, 'label' => $label, 'group' => 'Trainings',
                'dom_id' => 'access-feature-'.Str::slug(str_replace('.', '-', $key)), 'user_flag' => true];
        }
        return $features;
    }

    public function destroyTrainingFlag(string $feature, User $user): RedirectResponse
    {
        abort_unless(isset(self::TRAINING_FLAGS[$feature]), 404);
        $user->update([self::TRAINING_FLAGS[$feature] => false]);
        return redirect()->route('admin.access.index')
            ->with('active_access_feature', $feature)
            ->with('success', 'Access removed.');
    }

    private function isManagedFeature(string $featureKey): bool
    {
        return array_key_exists($featureKey, $this->managedFeatures());
    }
}
