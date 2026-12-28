<?php

namespace App\Providers;

use App\Models\Component;
use App\Models\Workorder;
use App\Models\Tdr;
use App\Models\TdrProcess;
use App\Models\User;
use App\Observers\ComponentObserver;
use App\Observers\TdrObserver;
use App\Observers\TdrProcessObserver;
use App\Observers\WorkorderObserver;
use App\Observers\WorkStagePhotoObserver;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use RuntimeException;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     *
     * @return void
     */
    public function register()
    {
        $this->app->scoped(\App\Services\BushingDocumentFamily::class);
        $this->app->singleton('valuestore', function () {
            return \Spatie\Valuestore\Valuestore::make(storage_path('app/private/setting.json'));
        });

        $values = $this->app->valuestore->all();

        $this->app->bind('settings', function () use ($values) {
            return $values;
        });
    }

    /**
     * Bootstrap any application services.
     *
     * @return void
     */
    public function boot(): void
    {
        \Spatie\MediaLibrary\MediaCollections\Models\Media::deleting(static function ($media) {
            abort_if(\App\Services\EcDocumentLibrary::inUse($media), 409, 'This PDF is still in use. Detach its links first.');
        });
        $this->guardDatabaseSafety();

        Blade::if('role', function (string $role) {
            return auth()->check() && auth()->user()->roleIs($role);
        });

        Blade::if('hasanyrole', function (string $roles) {
            return auth()->check() && auth()->user()->hasAnyRole($roles);
        });

        Blade::if('roles', function (string $roles) {
            if (! auth()->check()) {
                return false;
            }

            // 'Admin|Manager' -> ['Admin', 'Manager']
            $rolesArray = explode('|', $roles);

            return auth()->user()->roleIs($rolesArray);
        });

        Blade::if('admin', function () {
            return auth()->check() && auth()->user()->roleIs('Admin');
        });

        Blade::if('systemadmin', function () {
            return auth()->check() && auth()->user()->isSystemAdmin();
        });

        Blade::if('notrole', function (string $role) {
            return auth()->check() && ! auth()->user()->roleIs($role);
        });

        Blade::if('notroles', function (string $roles) {
            if (! auth()->check()) {
                return false;
            }

            $rolesArray = explode('|', $roles);

            return ! auth()->user()->roleIs($rolesArray);
        });

        Blade::directive('projectDate', function ($expression) {
            return "<?php echo e(format_project_date({$expression}) ?? '-'); ?>";
        });

        Workorder::observe(WorkorderObserver::class);
        Media::observe(WorkStagePhotoObserver::class);
        Tdr::observe(TdrObserver::class);
        TdrProcess::observe(TdrProcessObserver::class);
        Component::observe(ComponentObserver::class);
        foreach ([\App\Models\TdrProcess::class, \App\Models\WorkorderStdProcess::class] as $processModel) {
            $processModel::saved(fn ($process) => app(\App\Services\ProcessReminderCloser::class)->afterSave($process));
        }


        View::composer($this->printFormViews(), function (): void {
            $this->disableDebugbarForResponse();
        });

        View::composer($this->mobileViews(), function (): void {
            $this->disableDebugbarForResponse();
        });

        View::composer(['admin.master', 'admin.index'], function ($view): void {
            $backgroundUrl = null;
            $internetBackgroundEnabled = false;
            $internetBackgroundControls = false;
            $birthdayBackgroundEligible = false;
            $birthdayBackgroundState = ['active' => false, 'url' => null, 'caption' => '', 'expires_at' => null];

            if (auth()->check()) {
                /** @var User $user */
                $user = auth()->user();
                $backgrounds = app(\App\Services\UserProjectBackground::class);
                $backgroundMode = app(\App\Services\InternetProjectBackground::class)->settings($user)['mode'] ?? 'manual';
                if ($backgroundMode !== 'off' && $backgrounds->current($user)) $backgroundUrl = $backgrounds->url($user);
                $internetBackgroundEnabled = $backgroundMode === 'internet';
                $internetBackgroundControls = in_array($backgroundMode, ['off', 'internet'], true);
                if ($view->name() === 'admin.master' && request()->routeIs('cabinet.index')) {
                    $birthdayBackground = app(\App\Services\BirthdayProjectBackground::class);
                    $birthdayBackgroundEligible = $birthdayBackground->isStaff($user);
                    if ($birthdayBackgroundEligible) {
                        $birthdayBackgroundState = $birthdayBackground->state($user);
                    }
                }
            }

            $view->with('userProjectBackgroundUrl', $backgroundUrl);
            $view->with('internetBackgroundEnabled', $internetBackgroundEnabled);
            $view->with('internetBackgroundControls', $internetBackgroundControls);
            $view->with('birthdayBackgroundEligible', $birthdayBackgroundEligible);
            $view->with('birthdayBackgroundState', $birthdayBackgroundState);
        });
    }

    /**
     * @return array<int, string>
     */
    private function printFormViews(): array
    {
        return [
            'admin.tdrs.wo_BoxTitle',
            'admin.tdrs.wo_ProcessForm',
            'admin.tdrs.in-process-check-sheet',
            'admin.tdrs.tdrForm',
            'admin.tdrs.prlForm',
            'admin.tdrs.specProcessForm',
            'admin.tdrs.specProcessFormEmp',
            'admin.tdrs.logCardForm',
            'admin.tdrs.ndtFormStd',
            'admin.tdrs.cadFormStd',
            'admin.tdrs.stressFormStd',
            'admin.tdrs.paintFormStd',
            'admin.trainings.form112',
            'admin.trainings.form132',
            'admin.tdr-processes.processesForm',
            'admin.tdr-processes.travelForm',
            'admin.tdr-processes.packageForms',
            'admin.extra_processes.processesForm',
            'admin.wo_bushings.processesForm',
            'admin.wo_bushings.specProcessForm',
            'admin.rm_reports.rmRecordForm',
            'admin.quality.forms.specProcessForm',
            'admin.log_card.logCardForm',
            'admin.log_card.logCardForm2',
            'admin.log_card.logCardForm3',
            'admin.transfers.transferForm',
            'admin.transfers.transfersForm',
        ];
    }

    /**
     * @return array<int, string>
     */
    private function mobileViews(): array
    {
        return [
            'mobile.*',
        ];
    }

    private function disableDebugbarForResponse(): void
    {
        if (! $this->app->bound('debugbar')) {
            return;
        }

        $debugbar = $this->app->make('debugbar');

        if (method_exists($debugbar, 'disable')) {
            $debugbar->disable();
        }
    }

    private function guardDatabaseSafety(): void
    {
        $connection = (string) config('database.default');
        $database = (string) config("database.connections.{$connection}.database", '');
        $normalizedDatabase = strtolower(trim($database));

        if (app()->environment('testing') && ! $this->isTestingDatabaseName($normalizedDatabase)) {
            throw new RuntimeException(sprintf(
                'Refusing to boot testing environment against non-testing database [%s] on connection [%s].',
                $database !== '' ? $database : 'undefined',
                $connection
            ));
        }

        if (! app()->runningInConsole()) {
            return;
        }

        $command = $_SERVER['argv'][1] ?? null;
        if (! in_array($command, ['migrate:fresh', 'migrate:refresh', 'migrate:reset', 'db:wipe'], true)) {
            return;
        }

        if ($this->isTestingDatabaseName($normalizedDatabase)) {
            return;
        }

        throw new RuntimeException(sprintf(
            'Refusing to run destructive database command [%s] against non-testing database [%s] on connection [%s].',
            $command,
            $database !== '' ? $database : 'undefined',
            $connection
        ));
    }

    private function isTestingDatabaseName(string $database): bool
    {
        return $database !== '' && str_contains($database, 'testing');
    }
}
