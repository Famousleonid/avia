<?php

namespace App\Providers;

use App\Models\ProjectSetting;
use App\Models\User;
use Illuminate\Foundation\Support\Providers\AuthServiceProvider as ServiceProvider;
use Illuminate\Support\Facades\Gate;

class AuthServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Gate::define('manager.qa', function (User $user) {
            return $user->canAccessQualityAssurancePage();
        });

        Gate::define('ec.access', function (User $user) {
            return $user->canAccessEcPage();
        });

        foreach (config('permissions') as $model => $actions) {
            foreach ($actions as $action => $rolesAllowed) {
                Gate::define("{$model}.{$action}", function ($user) use ($model, $action, $rolesAllowed) {
                    if ($user->isSystemAdmin()) {
                        return true;
                    }

                    if ($model === 'manuals' && in_array($action, ['viewAny', 'view'], true)) {
                        if ($user->hasFullManualsAccess()) {
                            return true;
                        }

                        if ($user->permittedManuals()->exists()) {
                            return true;
                        }
                    }

                    return $user->roleIs($rolesAllowed);
                });
            }
        }

        foreach (config('features', []) as $featureKey => $definition) {
            Gate::define("feature.{$featureKey}", function (User $user) use ($featureKey, $definition) {
                if (isset($definition['roles_setting'])) {
                    return in_array((int) $user->role_id, ProjectSetting::featureRoleIds($definition['roles_setting']), true)
                        || $user->hasExplicitFeatureAccess($featureKey);
                }
                if ($user->isSystemAdmin()) {
                    return true;
                }
                if (($definition['admin_only'] ?? false) === true) {
                    return $user->roleIs('Admin');
                }

                $rolesAllowed = $definition['roles'] ?? [];
                $userIds = array_map(static fn ($id) => (int) $id, $definition['user_ids'] ?? []);
                $allowIsAdmin = (bool) ($definition['allow_is_admin'] ?? false);

                if ($user->hasExplicitFeatureAccess($featureKey)) {
                    return true;
                }

                if ($allowIsAdmin && $user->isAdmin()) {
                    return true;
                }

                if ($rolesAllowed !== [] && $user->roleIs($rolesAllowed)) {
                    return true;
                }

                if ($userIds !== [] && in_array((int) $user->id, $userIds, true)) {
                    return true;
                }

                return false;
            });
        }
    }
}
