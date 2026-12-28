<?php

use App\Http\Controllers\Admin\AccessController;
use App\Http\Controllers\Admin\ActivityLogController;
use App\Http\Controllers\Admin\CabinetController;
use App\Http\Controllers\Admin\ComponentController;
use App\Http\Controllers\Admin\ConditionController;
use App\Http\Controllers\Admin\CustomerController;
use App\Http\Controllers\Admin\DirectoryController;
use App\Http\Controllers\Admin\ExtraProcessController;
use App\Http\Controllers\Admin\GeneralTaskController;
use App\Http\Controllers\Admin\LibraryWorkStageController;
use App\Http\Controllers\Admin\LogCardController;
use App\Http\Controllers\Admin\LibraryCountryController;
use App\Http\Controllers\Admin\LibraryMarketingCompanyTypeController;
use App\Http\Controllers\Admin\LibraryUnitController;
use App\Http\Controllers\Admin\ManualProcessController;
use App\Http\Controllers\Admin\ManualProcessLockController;
use App\Http\Controllers\Admin\ManualPartLockController;
use App\Http\Controllers\Admin\ManualServiceBulletinController;
use App\Http\Controllers\Admin\ProcessController;
use App\Http\Controllers\Admin\ProjectSettingController;
use App\Http\Controllers\Admin\ReportController;
use App\Http\Controllers\Admin\RmReportController;
use App\Http\Controllers\Admin\SalesReportController;
use App\Http\Controllers\Admin\ServiceBulletinLogController;
use App\Http\Controllers\Admin\ShippingLogBookController;
use App\Http\Controllers\Admin\StdProcessAuditController;
use App\Http\Controllers\Admin\TaskController;
use App\Http\Controllers\Admin\ScrapReasonController;
use App\Http\Controllers\Admin\TdrController;
use App\Http\Controllers\Admin\TdrPrintFormController;
use App\Http\Controllers\Admin\WorkEstimateController;
use App\Http\Controllers\Admin\TdrUnitInspectionController;
use App\Http\Controllers\Admin\TdrProcessController;
use App\Http\Controllers\Admin\ToolController;
use App\Http\Controllers\Admin\TransferController;
use App\Http\Controllers\Admin\QualityAssuranceController;
use App\Http\Controllers\Admin\ManualController;
use App\Http\Controllers\Admin\ManualPartGroupController;
use App\Http\Controllers\Admin\MaterialController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\Admin\MainController;
use App\Http\Controllers\Admin\TrainingController;
use App\Http\Controllers\Admin\UnitController;
use App\Http\Controllers\Admin\UserUiSettingController;
use App\Http\Controllers\Admin\VendorController;
use App\Http\Controllers\Admin\VendorTrackingController;
use App\Http\Controllers\Admin\WorkorderController;
use App\Http\Controllers\Admin\UserGuideController;
use App\Http\Controllers\Admin\WorkorderStdProcessController;
use App\Http\Controllers\Admin\WorkorderKitPrlCrossoutController;
use App\Http\Controllers\Admin\WorkorderPartGroupSelectionController;
use App\Http\Controllers\Admin\WorkorderAssyConfigurationController;
use App\Http\Controllers\Admin\WoBushingController;
use App\Http\Controllers\Admin\ManualDimensionFigureController;
use App\Http\Controllers\Admin\ManualDimensionPointController;
use App\Http\Controllers\Admin\ManualParameterController;
use App\Http\Controllers\Admin\ManualRepairStepController;
use App\Http\Controllers\Admin\ManualFitController;
use App\Http\Controllers\Admin\MasterRuleController;
use App\Http\Controllers\Admin\ProcessDocumentController;
use App\Http\Controllers\Admin\ManualInspectionComponentController;
use App\Http\Controllers\Admin\ManualRepairProcedureController;
use App\Http\Controllers\Admin\MarketingController;
use App\Http\Controllers\Admin\MarketingWoFileController;
use App\Http\Controllers\Admin\SalesNotificationController;
use App\Http\Controllers\Admin\WoMeasurementController;
use App\Http\Controllers\Admin\MachiningController;
use App\Http\Controllers\Admin\PaintController;
use App\Http\Controllers\Admin\ManualStdProcessController;
use App\Http\Controllers\Admin\NotificationEventRuleController;
use App\Http\Controllers\Admin\PageVisitStatController;
use App\Http\Controllers\Admin\DateNotificationController;
use App\Http\Controllers\Front\FrontController;
use App\Http\Controllers\General\MediaController;
use App\Http\Controllers\General\NotificationController;
use App\Http\Controllers\Mobile\MobileComponentController;
use App\Http\Controllers\Mobile\MobileController;
use App\Http\Controllers\Mobile\MobileLogCardController;
use App\Http\Controllers\Mobile\ShippingDraftRecognitionController;
use App\Http\Controllers\Mobile\MobileProcessController;
use App\Http\Controllers\Mobile\MobileTaskController;
use App\Http\Controllers\Api\Mobile\MobileApiController;
use App\Http\Controllers\PrintMarkController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\Auth\RequiredPasswordChangeController;
use App\Support\Device;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Admin\ManualCsvController;
use App\Http\Controllers\Admin\AiAgentController;
use App\Http\Controllers\Admin\DatabaseBackupController;
use App\Http\Controllers\Admin\EcController;

Auth::routes(['verify' => true, 'register' => false]);

// Keep previously issued Android update links working after moving APKs out of public/.
Route::get('/app/{filename}', [\App\Http\Controllers\Api\Android\AndroidApiController::class, 'downloadBuild'])
    ->where('filename', 'aviatechnik-v[0-9]+(?:\.[0-9]+)*\.apk')
    ->name('android.download.legacy');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::prefix('paint-documents')->middleware('can:feature.paint')->group(function () {
        Route::get('aircraft', [\App\Http\Controllers\Admin\PaintDocumentController::class, 'aircraft'])->name('paint.documents.aircraft');
        Route::post('aircraft', [\App\Http\Controllers\Admin\PaintDocumentController::class, 'storeAircraft'])->name('paint.documents.aircraft.store');
        Route::patch('aircraft/{aircraft}', [\App\Http\Controllers\Admin\PaintDocumentController::class, 'updateAircraft'])->name('paint.documents.aircraft.update');
        Route::get('aircraft/{aircraft}/files', [\App\Http\Controllers\Admin\PaintDocumentController::class, 'index'])->name('paint.documents.index');
        Route::post('aircraft/{aircraft}/files', [\App\Http\Controllers\Admin\PaintDocumentController::class, 'store'])->name('paint.documents.store');
        Route::get('aircraft/{aircraft}/files/{media}', [\App\Http\Controllers\Admin\PaintDocumentController::class, 'show'])->name('paint.documents.show');
        Route::delete('aircraft/{aircraft}/files/{media}', [\App\Http\Controllers\Admin\PaintDocumentController::class, 'destroy'])->name('paint.documents.destroy');
    });
    Route::get('/password/required', [RequiredPasswordChangeController::class, 'edit'])
        ->name('password.required');
    Route::post('/password/required', [RequiredPasswordChangeController::class, 'update'])
        ->name('password.required.update');
});

Route::get('/clear', function () {
    abort_unless(auth()->user()?->roleIs('Admin'), 403);

    Artisan::call('cache:clear');
    Artisan::call('config:cache');
    Artisan::call('view:clear');
    Artisan::call('route:clear');
    Artisan::call('optimize:clear');

    return 'Cache cleared successfully';
})->middleware(['auth', 'verified', 'desktop']);


Route::get('/front', [FrontController::class, 'index'])->name('front.index');
Route::view('/privacy', 'public.privacy')->name('public.privacy');
Route::view('/support', 'public.support')->name('public.support');
Route::get('/', function (\Illuminate\Http\Request $request) {
    if (!Auth::check()) {
        return view('front.index');
    }
    return redirect(Device::homePath($request));
})->name('home');

Route::get('/p/{token}', [PrintMarkController::class, 'show'])
    ->where('token', '[A-Za-z0-9]{8,24}')
    ->middleware('throttle:60,1')
    ->name('print-mark.show');

Route::middleware(['auth', 'verified', 'desktop'])->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::get('/cabinet/profile', [ProfileController::class, 'edit'])->name('cabinet.profile');
    Route::put('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::post('/profile/password', [ProfileController::class, 'changePassword'])->name('profile.password');
});

Route::get('/stat', [PageVisitStatController::class, 'index'])
    ->middleware(['auth', 'verified', 'desktop', 'isAdmin'])
    ->name('admin.page-visits.index');

Route::post('/stat/cleanup/preview', [PageVisitStatController::class, 'cleanupPreview'])
    ->middleware(['auth', 'verified', 'desktop', 'isAdmin'])
    ->name('admin.page-visits.cleanup-preview');
Route::delete('/stat/cleanup', [PageVisitStatController::class, 'cleanup'])
    ->middleware(['auth', 'verified', 'desktop', 'isAdmin'])
    ->name('admin.page-visits.cleanup');

Route::middleware(['auth'])->get('/session/heartbeat', function (\Illuminate\Http\Request $request) {
    return response()->json([
        'ok' => true,
        'user_id' => $request->user()?->id,
        'csrf_token' => csrf_token(),
        'server_time' => now()->toIso8601String(),
    ])->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
})->name('session.heartbeat');
Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/user-ui-settings', [UserUiSettingController::class, 'index'])->name('user-ui-settings.index');
    Route::post('/user-ui-settings', [UserUiSettingController::class, 'store'])->name('user-ui-settings.store');
});

Route::get('/admin/user-guide', [UserGuideController::class, 'index'])
    ->middleware(['auth', 'verified', 'desktop'])
    ->name('admin.user-guide');

// ----------------------- Mobile route -----------------------------------------------------------------
Route::prefix('mobile')->name('mobile.')->middleware(['auth','verified'])->group(function () {

    // --- general pages  ---
    Route::get('/', [MobileController::class, 'index'])->name('index');
    Route::get('/show/{workorder}', [MobileController::class, 'show'])->name('show');
    Route::patch('/workorders/{workorder}/storage', [MobileController::class, 'updateStorage'])->name('workorders.storage.update');
    Route::patch('/workorders/{workorder}/arrival-box', [MobileController::class, 'updateArrivalBox'])->name('workorders.arrival-box.update');
    Route::get('/draft', [MobileController::class, 'createDraft'])->name('draft');
    Route::post('/workorders/draft', [MobileController::class, 'storeDraft'])->name('draft.store');
    Route::post('/draft/units/pending', [MobileController::class, 'storePendingDraftUnit'])->name('draft.units.pending.store');
    Route::post('/draft/nameplate/recognize', [ShippingDraftRecognitionController::class, 'recognize'])
        ->name('draft.nameplate.recognize');

    // --- tasks ---
    Route::get('/tasks/{workorder}', [MobileTaskController::class, 'tasks'])->name('tasks');
    Route::post('/tasks/by-workorder', [MobileTaskController::class, 'getTasksByWorkorder'])->name('tasks.byWorkorder');
    Route::post('/tasks/store', [MobileTaskController::class, 'storeMain'])->name('tasks.store');
    Route::post('/tasks/update-dates', [MobileTaskController::class, 'updateMainDates'])->name('tasks.updateDates');

    // --- components ---
    Route::get('/components/{workorder}', [MobileComponentController::class, 'components'])->name('components');
    Route::post('/component/store', [MobileComponentController::class, 'componentStore'])->name('component.store');
    Route::patch('/components/{component}', [MobileComponentController::class, 'update'])->name('components.update');
    Route::post('/components/quick-store', [MobileComponentController::class, 'quickStore'])->name('components.quickStore');
    Route::post('/workorders/components/attach', [MobileComponentController::class, 'storeAttach'])->name('workorders.components.attach');
    Route::patch('/workorders/components/attach/{tdr}', [MobileComponentController::class,'updateAttach'])->name('workorders.components.attach.update');
    Route::delete('/workorders/components/attach/{tdr}', [MobileComponentController::class, 'destroyAttach'])->name('workorders.components.attach.destroy');

    Route::post('/components/{component}/photo', [MobileComponentController::class, 'updatePhoto'])->name('components.updatePhoto');

    // --- process ---
    Route::get('/process/{workorder}', [MobileProcessController::class, 'process'])->name('process');

    // --- Log Card (web mobile; shared persistence with the mobile API) ---
    Route::middleware('mobile.log-card.role')->group(function () {
        Route::get('/log-card/{workorder}', [MobileLogCardController::class, 'index'])->name('log-card');
        Route::get('/log-card/{workorderId}/data', [MobileApiController::class, 'logCard'])->name('log-card.data');
        Route::get('/log-card/{workorderId}/template', [MobileApiController::class, 'logCardTemplate'])->name('log-card.template');
        Route::post('/log-card/{workorderId}/data', [MobileApiController::class, 'storeLogCard'])->name('log-card.store');
        Route::put('/log-card/{workorderId}/data', [MobileApiController::class, 'updateLogCard'])->name('log-card.update');
        Route::patch('/log-card/data/{logCard}/rows/{row}', [MobileApiController::class, 'updateLogCardRow'])
            ->whereNumber('row')->name('log-card.rows.update');
        Route::patch('/log-card/data/{logCard}/rows/{row}/variant', [MobileApiController::class, 'updateLogCardRowVariant'])
            ->whereNumber('row')->name('log-card.rows.variant.update');
        Route::patch('/log-card/data/{logCard}/rows/{row}/assembly', [MobileApiController::class, 'updateLogCardRowAssembly'])
            ->whereNumber('row')->name('log-card.rows.assembly.update');
        Route::post('/log-card/{workorder}/photo', [MobileLogCardController::class, 'storePhoto'])->name('log-card.photo.store');
    });

    // --- materials (оставляем в MobileController, либо позже вынесем в MobileMaterialController) ---
    Route::get('/materials', [MobileController::class, 'materials'])->name('materials');
    Route::post('/materials/{id}/update-description', [MobileController::class, 'updateMaterialDescription'])
        ->name('materials.updateDescription'); // фикс имени (без mobile.mobile...)
    Route::get('/paint', [MobileController::class, 'paint'])->name('paint');
    Route::post('/paint/position', [MobileController::class, 'setPaintPosition'])
        ->middleware('can:feature.paint.mobile_queue')->name('paint.position');
    Route::patch('/paint/{kind}/{process}/finish', [MobileController::class, 'updatePaintFinish'])
        ->where('kind', 'std|part')->whereNumber('process')->name('paint.finish');
    Route::post('/paint/lost', [MobileController::class, 'storePaintLost'])->name('paint.lost.store');
    Route::delete('/paint/lost/{paint}', [MobileController::class, 'destroyPaintLost'])->name('paint.lost.destroy');

    Route::get('/machining', [MobileController::class, 'machining'])->name('machining');
    Route::post('/machining/{workorder}/photo', [MobileController::class, 'storeMachiningWorkorderPhoto'])
        ->name('machining.workorder.photo.store');
    Route::post('/machining/{workorder}/doc-pdf', [MobileController::class, 'storeMachiningWorkorderDocPdf'])
        ->name('machining.workorder.doc_pdf.store');
    Route::get('/machining/{workorder}/machining-photos', [MobileController::class, 'machiningWorkorderPhotos'])
        ->name('machining.workorder.machining-photos');
    Route::get('/machining/{workorder}/pdfs', [MobileController::class, 'machiningWorkorderPdfs'])
        ->name('machining.workorder.pdfs');
    Route::delete('/machining/{workorder}/media/{media}', [MobileController::class, 'destroyMachiningWorkorderMedia'])
        ->name('machining.workorder.media.destroy');
    Route::get('/machining/{workorder}', [MobileController::class, 'machiningWorkorder'])->name('machining.workorder');
    Route::patch('/machining/steps/{machiningWorkStep}', [MobileController::class, 'updateMachiningWorkStepMobile'])
        ->name('machining.steps.update');

    // --- media ---
    Route::post('/workorders/photo/{workorder}', [MediaController::class, 'store_photo_workorders'])->name('workorders.media.store');
    Route::delete('/workorders/photo/delete/{id}', [MediaController::class, 'delete_photo'])->name('workorders.photo.delete');
    Route::get('/workorders/photos/{id}', [MediaController::class, 'get_photos'])->name('workorders.photos');


    // --- profile ---
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile');
    Route::put('/profile', [ProfileController::class, 'update'])->name('update.profile');
    Route::post('/change_password/user', [ProfileController::class, 'changePassword'])->name('profile.changePassword');
});

// ----------------------Auth route ------------------------------------------------------------------------

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/manuals/{manual}/drawings', [\App\Http\Controllers\Admin\ManualDrawingController::class, 'index'])->name('manuals.drawings.index');
    Route::post('/manuals/{manual}/drawings', [\App\Http\Controllers\Admin\ManualDrawingController::class, 'store'])->name('manuals.drawings.store');
    Route::get('/manuals/{manual}/drawings/{media}', [\App\Http\Controllers\Admin\ManualDrawingController::class, 'show'])->name('manuals.drawings.show');
    Route::patch('/manuals/{manual}/drawings/{media}', [\App\Http\Controllers\Admin\ManualDrawingController::class, 'update'])->name('manuals.drawings.update');
    Route::delete('/manuals/{manual}/drawings/{media}', [\App\Http\Controllers\Admin\ManualDrawingController::class, 'destroy'])->name('manuals.drawings.destroy');
});

Route::group(['middleware' => ['auth', 'verified', 'desktop']], function () {
    Route::get('/stock', [\App\Http\Controllers\Admin\StockController::class, 'index'])->middleware('can:feature.stock')->name('stock.index');
    Route::get('/wo-status', [\App\Http\Controllers\Admin\WorkorderStatusController::class, 'index'])->name('workorders.status');
    Route::get('/wo-status/efficiency', [\App\Http\Controllers\Admin\WorkorderStatusController::class, 'efficiency'])->middleware('can:feature.wo_status.efficiency')->name('workorders.status.efficiency');
    Route::get('/wo-status/unit-history', [\App\Http\Controllers\Admin\QuantumUnitHistoryController::class, 'index'])->name('workorders.status.unit-history');
    Route::get('/wo-status/reports', [\App\Http\Controllers\Admin\WorkorderReportsController::class, 'index'])->name('workorders.status.reports');
    Route::get('/wo-status/estimates', [\App\Http\Controllers\Admin\WorkorderReportsController::class, 'index'])->defaults('kind', 'estimate')->name('workorders.status.estimates');
    Route::get('/wo-status/disposition', [\App\Http\Controllers\Admin\WorkorderReportsController::class, 'index'])->defaults('kind', 'disposition')->name('workorders.status.disposition');
    Route::get('/wo-status/{workorder}/{section}', [\App\Http\Controllers\Admin\WorkorderStatusController::class, 'panel'])
        ->whereIn('section', ['processes', 'parts', 'forecast'])->name('workorders.status.panel');
    Route::patch('/wo-status/{workorder}/completion-date', [\App\Http\Controllers\Admin\WorkorderStatusController::class, 'updateCompletionDate'])->name('workorders.status.completion-date');

    Route::get('/cabinet', [CabinetController::class, 'index'])->name('cabinet.index');
    Route::get('/paint', [PaintController::class, 'index'])->middleware('can:feature.paint')->name('paint.index');
    Route::post('/paint/reorder', [PaintController::class, 'reorder'])->middleware('can:feature.paint')->name('paint.reorder');
    Route::post('/paint/add', [PaintController::class, 'addToQueue'])->middleware('can:feature.paint')->name('paint.add');
    Route::post('/paint/position', [PaintController::class, 'setPosition'])->middleware('can:feature.paint')->name('paint.position');
    Route::post('/paint/lost', [PaintController::class, 'storeLost'])->middleware('can:feature.paint')->name('paint.lost.store');
    Route::delete('/paint/lost/{paint}', [PaintController::class, 'destroyLost'])->middleware('can:feature.paint')->name('paint.lost.destroy');

    Route::get('/machining', [MachiningController::class, 'index'])->middleware('can:feature.machining')->name('machining.index');
    Route::get('/machining/table-fragment', [MachiningController::class, 'tableFragment'])->middleware('can:feature.machining')->name('machining.table_fragment');
    Route::post('/machining/reorder', [MachiningController::class, 'reorder'])->middleware('can:feature.machining')->name('machining.reorder');
    Route::post('/machining/add', [MachiningController::class, 'addToQueue'])->middleware('can:feature.machining')->name('machining.add');
    Route::post('/machining/position', [MachiningController::class, 'setPosition'])->middleware('can:feature.machining')->name('machining.position');
    Route::patch('/machining/work-steps/{machiningWorkStep}', [MachiningController::class, 'updateMachiningWorkStep'])->middleware('can:feature.machining')->name('machining.work_steps.update');
    Route::patch('/tdr-processes/{tdrProcess}/working-steps-count', [MachiningController::class, 'updateTdrWorkingStepsCount'])->middleware('can:feature.machining')->name('machining.tdr_working_steps_count');
    Route::patch('/wo-bushing-batches/{woBushingBatch}/working-steps-count', [MachiningController::class, 'updateBatchWorkingStepsCount'])->middleware('can:feature.machining')->name('machining.batch_working_steps_count');
    Route::patch('/wo-bushing-processes/{woBushingProcess}/working-steps-count', [MachiningController::class, 'updateProcessWorkingStepsCount'])->middleware('can:feature.machining')->name('machining.process_working_steps_count');

    Route::get('/image/show/thumb/{mediaId}/{modelId}/{mediaName}', [MediaController::class, 'showThumb'])->name('image.show.thumb');
    Route::get('/image/show/big/{mediaId}/{modelId}/{mediaName}',[MediaController::class, 'showBig'])->name('image.show.big');
    Route::patch('/workorders/media/{media}/move', [MediaController::class, 'move_workorder_media'])->name('workorders.media.move');
    Route::post('/workorders/{workorder}/media/upload', [MediaController::class, 'upload_workorder_media'])->name('workorders.media.upload');
    // Route::patch('/workorders/{workorder}/media/reorder', [MediaController::class, 'reorder_workorder_media'])->name('workorders.media.reorder');
    Route::get('/workorders/download/{id}/group/{group}', [WorkorderController::class, 'downloadGroup'])->name('workorders.downloadGroup');
    Route::get('/shipping-log-book', [ShippingLogBookController::class, 'index'])->name('shipping-log-book.index');
    Route::patch('/shipping-log-book/{workorder}', [ShippingLogBookController::class, 'update'])->name('shipping-log-book.update');
    Route::get('/sales-reports', [SalesReportController::class, 'index'])->name('sales-reports.index');

    Route::post('/users/avatar/{id}', [MediaController::class, 'store_avatar'])->name('avatar.media.store');
    Route::get('workorders-logs', [\App\Http\Controllers\Admin\WorkorderController::class, 'logs'])->name('workorders.logs');
    Route::get('/workorders/{workorder}/logs-json', [WorkorderController::class, 'logsForWorkorder'])->name('workorders.logs-json');
    Route::get('/workorders/check-number', [WorkorderController::class, 'checkNumber'])->name('workorders.checkNumber');
    Route::get('/tools', [ToolController::class, 'index'])->name('tools.index');
    Route::post('/tools/save', [ToolController::class, 'save'])->name('tools.save');
    Route::middleware('can:feature.marketing')->group(function () {
        Route::get('/marketing', [MarketingController::class, 'index'])->name('marketing.index');
        Route::get('/marketing/notifications', [SalesNotificationController::class, 'index'])->name('marketing.notifications.index');
        Route::post('/marketing/notifications/urgent', [SalesNotificationController::class, 'storeUrgent'])->name('marketing.notifications.urgent');
        Route::patch('/marketing/notifications/{notice}/read', [SalesNotificationController::class, 'markRead'])
            ->whereNumber('notice')->name('marketing.notifications.read');
        Route::delete('/marketing/notifications/{notice}', [SalesNotificationController::class, 'destroy'])
            ->whereNumber('notice')->name('marketing.notifications.destroy');
        Route::delete('/marketing/notifications', [SalesNotificationController::class, 'clearCategory'])->name('marketing.notifications.clear');
        Route::patch('/marketing/settings/wo-estimate-email', [MarketingController::class, 'updateWoEstimateEmailSettings'])
            ->name('marketing.settings.wo-estimate-email.update');
        Route::post('/marketing/settings/wo-estimate-email/preview', [MarketingController::class, 'previewWoEstimateEmail'])
            ->name('marketing.settings.wo-estimate-email.preview');
        Route::get('/marketing/customers', [MarketingController::class, 'customers'])->name('marketing.customers.index');
        Route::get('/marketing/cities', [MarketingController::class, 'cities'])->name('marketing.cities');
        Route::post('/marketing/customers', [MarketingController::class, 'storeCustomer'])->name('marketing.customers.store');
        Route::get('/marketing/customers/{customer}', [MarketingController::class, 'showCustomer'])->name('marketing.customers.show');
        Route::patch('/marketing/customers/{customer}/profile', [MarketingController::class, 'updateProfile'])->name('marketing.customers.profile.update');
        Route::get('/marketing/customers/{customer}/workorders', [MarketingController::class, 'customerWorkorders'])->name('marketing.customers.workorders');
        Route::get('/marketing/workorders', [MarketingController::class, 'allWorkorders'])->name('marketing.workorders.index');
        Route::get('/marketing/workorders/{workorder}/stage-history', [MarketingController::class, 'workorderStageHistory'])
            ->name('marketing.workorders.stage-history');
        Route::patch('/marketing/workorders/{workorder}/sales-fields', [MarketingController::class, 'updateWorkorderSalesFields'])->name('marketing.workorders.sales-fields.update');
        Route::patch('/marketing/workorders/{workorder}/approval', [MarketingController::class, 'updateWorkorderApproval'])->name('marketing.workorders.approval.update');
        Route::get('/marketing/workorders/{workorder}/files', [MarketingWoFileController::class, 'index'])->name('marketing.workorders.files.index');
        Route::post('/marketing/workorders/{workorder}/files', [MarketingWoFileController::class, 'store'])->name('marketing.workorders.files.store');
        Route::post('/marketing/workorders/{workorder}/files/notifications', [MarketingWoFileController::class, 'notifyRecipients'])
            ->name('marketing.workorders.files.notify');
        Route::get('/marketing/workorders/{workorder}/files/{marketingWoFile}/open', [MarketingWoFileController::class, 'open'])
            ->withoutMiddleware('desktop')->name('marketing.workorders.files.open');
        Route::get('/marketing/workorders/{workorder}/files/{marketingWoFile}/preview', [MarketingWoFileController::class, 'preview'])->name('marketing.workorders.files.preview');
        Route::get('/marketing/workorders/{workorder}/files/{marketingWoFile}/download', [MarketingWoFileController::class, 'download'])->name('marketing.workorders.files.download');
        Route::delete('/marketing/workorders/{workorder}/files/{marketingWoFile}', [MarketingWoFileController::class, 'destroy'])->name('marketing.workorders.files.destroy');
        Route::get('/marketing/customers/{customer}/sales-report', [MarketingController::class, 'customerSalesReport'])->name('marketing.customers.sales-report');
        Route::get('/marketing/sales-report/aircraft', [MarketingController::class, 'aircraftSalesReport'])->name('marketing.sales-report.aircraft');
        Route::get('/marketing/sales-report/component', [MarketingController::class, 'componentSalesReport'])->name('marketing.sales-report.component');
        Route::post('/marketing/customers/{customer}/contacts', [MarketingController::class, 'storeContact'])->name('marketing.contacts.store');
        Route::patch('/marketing/contacts/{contact}', [MarketingController::class, 'updateContact'])->name('marketing.contacts.update');
        Route::delete('/marketing/contacts/{contact}', [MarketingController::class, 'destroyContact'])->name('marketing.contacts.destroy');
        Route::post('/marketing/customers/{customer}/notes', [MarketingController::class, 'storeNote'])->name('marketing.notes.store');
        Route::patch('/marketing/notes/{note}', [MarketingController::class, 'updateNote'])->name('marketing.notes.update');
        Route::delete('/marketing/notes/{note}', [MarketingController::class, 'destroyNote'])->name('marketing.notes.destroy');
    });
    Route::resource('/users', UserController::class);
    Route::resource('/mains', MainController::class)->only(['store', 'update']);
    Route::get('/mains/resolve-workorder-number', [MainController::class, 'resolveWorkorderNumber'])->name('mains.resolve-workorder-number');
    Route::get('/mains/{workorder}', [MainController::class, 'show'])->name('mains.show');
    Route::get('/mains/{workorder}/scraps/{scrap}/part-processes', [MainController::class, 'scrapProcesses'])
        ->whereNumber('scrap')->name('mains.scrap-processes');
    Route::get('/mains/{workorder}/archived-tasks', [MainController::class, 'archivedTasks'])->name('mains.archived-tasks');
    Route::get('/mains/{workorder}/task-history/{task}', [MainController::class, 'taskHistory'])
        ->whereNumber('task')->name('mains.task-history');
    Route::get('/mains/{workorder}/photos', [MainController::class, 'photos'])->name('mains.photos');
    Route::prefix('/mains/{workorder}/disposition-report')->name('disposition-report.')
        ->middleware(['can:feature.disposition_report', 'can:workorders.view,workorder'])
        ->controller(\App\Http\Controllers\Admin\DispositionReportController::class)->group(function () {
            Route::get('/', 'show')->name('show');
            Route::put('/', 'save')->name('save');
            Route::post('/layout', 'layout')->name('layout');
            Route::post('/preview', 'preview')->name('preview');
            Route::post('/pdf', 'exportPdf')->name('pdf');
            Route::post('/xls', 'exportXls')->name('xls');
        });
    Route::get('/mains/{workorder}/bushing-guide', [\App\Http\Controllers\Admin\ManualBushingGuideController::class, 'show'])->name('bushing-guide.show');
    Route::put('/mains/{workorder}/bushing-guide', [\App\Http\Controllers\Admin\ManualBushingGuideController::class, 'update'])->name('bushing-guide.update');
    Route::get('/mains/{workorder}/bushing-guide/history', [\App\Http\Controllers\Admin\ManualBushingGuideController::class, 'history'])->name('bushing-guide.history');
    Route::get('/mains/{workorder}/parts', [MainController::class, 'parts'])->name('mains.parts');
    Route::get('/mains/{workorder}/quantum-ro-lines', [MainController::class, 'quantumRoLines'])->name('mains.quantum-ro-lines');
    Route::patch('/mains/{workorder}/wo-bushing-process-group/{process}/repair-order', [MainController::class, 'updateWoBushingProcessGroupRepairOrder'])->name('mains.wo_bushing_group.repair_order');
    Route::patch('/mains/{workorder}/wo-bushing-process-group/{process}/dates', [MainController::class, 'updateWoBushingProcessGroupDates'])->name('mains.wo_bushing_group.dates');

    Route::get('/workorders/quick-open-search', [WorkorderController::class, 'quickOpenSearch'])->name('workorders.quick-open-search');
    Route::get('/workorders/draft-matches', [WorkorderController::class, 'draftMatches'])->name('workorders.draft-matches');
    Route::get('/workorders/{workorder}/scope-options', [\App\Http\Controllers\Admin\WorkorderScopeController::class, 'options'])->name('workorders.scope-options');
    Route::resource('/workorders', WorkorderController::class);
    Route::patch('/workorders/{workorder}/manuals/usage', [WorkorderController::class, 'updateManualUsage'])->name('workorders.manuals.usage');
    Route::delete('/workorders/{workorder}/force', [WorkorderController::class, 'forceDestroy'])->name('workorders.forceDestroy');

        Route::post('workorders/{workorder}/inspection', [WorkorderController::class, 'updateInspect'])->name('workorders.inspection');
        Route::get('/workorders/{id}/photos', [WorkorderController::class, 'photos'])->name('workorders.photos');
        Route::get('/workorders/download/{id}/all', [WorkorderController::class, 'downloadAllGrouped'])->name('workorders.downloadAllGrouped');
        Route::delete('/workorders/photo/delete/{id}', [MediaController::class, 'delete_photo'])->name('workorders.photo.delete');
        Route::patch('/workorders/{workorder}/notes', [WorkorderController::class, 'updateNotes'])->name('workorders.notes.update');
        Route::patch('/workorders/{workorder}/notes/appearance', [WorkorderController::class, 'updateNotesAppearance'])->name('workorders.notes.appearance');
        Route::get('/workorders/{workorder}/notes/logs', [WorkorderController::class, 'notesLogs'])->name('workorders.notes.logs');

        // PDF Library routes
        Route::get('/workorders/{id}/pdfs', [WorkorderController::class, 'pdfs'])->name('workorders.pdfs');
        Route::post('/workorders/pdf/{id}', [MediaController::class, 'store_pdf_workorders'])->name('workorders.pdf.store');
        Route::get('/workorders/{workorderId}/pdf/{mediaId}/show', [MediaController::class, 'showPdf'])->name('workorders.pdf.show');
        Route::get('/workorders/{workorderId}/pdf/{mediaId}/download', [MediaController::class, 'downloadPdf'])->name('workorders.pdf.download');
        Route::get('/workorders/{workorder}/scans/{mediaId}', [MediaController::class, 'showWorkorderScan'])
            ->whereNumber('mediaId')->middleware('can:workorders.view,workorder')
            ->withoutMiddleware('desktop')->name('workorders.scans.show');
        Route::delete('/workorders/pdf/delete/{id}', [MediaController::class, 'delete_pdf'])->name('workorders.pdf.delete');
        Route::patch('/workorders/pdf/{id}/rename', [MediaController::class, 'rename_pdf'])->name('workorders.pdf.rename');

        Route::resource('/tdrs', TdrController::class)->except('create','edit', 'show');

        Route::get('tdrs/create/{id}', [TdrController::class, 'create'])->name('tdrs.create');
        Route::get('tdrs/edit/{id}', [TdrController::class, 'edit'])->name('tdrs.edit');
        Route::get('tdrs/edit-form/{id}', [TdrController::class, 'editForm'])->name('tdrs.editForm');

        Route::get('tdrs/show/{id}', [TdrController::class, 'show'])->name('tdrs.show');
        Route::middleware('can:workorders.estimate,workorder')->prefix('tdrs/{workorder}/work-estimate')->name('tdrs.work-estimate.')->group(function () {
            Route::get('/', [WorkEstimateController::class, 'edit'])->name('edit');
            Route::put('/', [WorkEstimateController::class, 'update'])->name('update');
            Route::get('/pdf', [WorkEstimateController::class, 'pdf'])->name('pdf');
            Route::get('/preview', [WorkEstimateController::class, 'pdf'])->defaults('inline', true)->name('preview');
            Route::get('/print', [WorkEstimateController::class, 'print'])->name('print');
        });
        Route::get('tdrs/show/{id}/fragments', [TdrController::class, 'showFragments'])->name('tdrs.show.fragments');
        Route::post('workorders/{workorder}/tdrs/order', [TdrController::class, 'reorder'])->name('tdrs.reorder');
        Route::get('tdrs/{workorder}/service-bulletin-log', [ServiceBulletinLogController::class, 'show'])->name('tdrs.serviceBulletinLog');
        Route::post('tdrs/{workorder}/service-bulletin-log', [ServiceBulletinLogController::class, 'update'])->name('tdrs.serviceBulletinLog.update');

        Route::get('tdrs/show2/{id}', function ($id) {
            return redirect()->route('tdrs.show', ['id' => $id], 301);
        });
        Route::get('tdrs/processes/{workorder_id}',[TdrController::class, 'processes'])->name('tdrs.processes');
        Route::get('tdrs/{id}/group-forms/{processNameId}', [TdrController::class, 'showGroupForms'])->name('tdrs.show_group_forms');
        Route::get('/tdrs/inspection/{workorder_id}',[TdrController::class, 'inspection'])->name('tdrs.inspection');
        Route::get('tdrs/logCardForm/{id}', [TdrPrintFormController::class, 'logCardForm'])->name('tdrs.logCardForm');
        Route::get('log_card/logCardForm/{id}', [LogCardController::class, 'logCardForm'])->name('log_card.logCardForm');
        Route::get('log_card/sertDistrForm/{id}', [LogCardController::class, 'sertDistrForm'])->name('log_card.sertDistrForm');
        Route::post('log_card/sertDistrForm/{id}', [LogCardController::class, 'updateDestructionCertificate'])->name('log_card.destruction_certificate.update');
        Route::get('log_card/{workorder}/manual-components/{manual}', [LogCardController::class, 'manualComponentsPartial'])->name('log_card.manual-components');
        Route::get('tdrs/woProcessForm/{id}', [TdrPrintFormController::class, 'wo_Process_Form'])->name('tdrs.woProcessForm');
        Route::get('tdrs/in-process-check-sheet/{workorder}', [\App\Http\Controllers\Admin\InProcessCheckSheetController::class, 'show'])->name('tdrs.inProcessCheckSheet');
        Route::get('tdrs/{workorder}/manual-print-form/{kind}', [\App\Http\Controllers\Admin\ManualPrintFormController::class, 'show'])
            ->where('kind', 'disassembly|assembly')->name('tdrs.manualPrintForm');
        Route::get('tdrs/woBoxTitle/{id}', [TdrPrintFormController::class, 'wo_BoxTitle'])->name('tdrs.wo_BoxTitle');

        Route::get('tdrs/log-card-partial/{workorder_id}', [LogCardController::class, 'partial'])->name('log_card.partial');
        Route::get('tdrs/transfers-partial/{workorder}', [TransferController::class, 'partial'])->name('transfers.partial');


        // TODO(tdr-refactor): Move TDR feature routes into dedicated route groups when the controller split is complete.
        Route::get('/tdrs/inspection/unit/{workorder_id}', [TdrUnitInspectionController::class, 'create'])->name('tdrs.inspection.unit');
        Route::get('/tdrs/inspection/component/{workorder_id}', [TdrController::class, 'inspectionComponent'])->name('tdrs.inspection.component');
        Route::get('tdrs/{workorder_id}/ndt-std', [TdrPrintFormController::class, 'ndtStd'])->name('tdrs.ndtStd');
        Route::get('tdrs/{workorder_id}/cad-std', [TdrPrintFormController::class, 'cadStd'])->name('tdrs.cadStd');
        Route::get('tdrs/{workorder_id}/paint-std', [TdrPrintFormController::class, 'paintStd'])->name('tdrs.paintStd');
        Route::get('tdrs/{workorder_id}/stress-std', [TdrPrintFormController::class, 'stressStd'])->name('tdrs.stressStd');
        Route::get('workorders/{workorder}/std-workflow/preview', [\App\Http\Controllers\Admin\WorkorderStdWorkflowController::class, 'preview'])->name('workorders.std-workflow.preview');
        Route::patch('workorders/{workorder}/std-workflow', [\App\Http\Controllers\Admin\WorkorderStdWorkflowController::class, 'apply'])->name('workorders.std-workflow.apply');
        Route::get('workorders/{workorder}/std-review/{std}/parts', [\App\Http\Controllers\Admin\WorkorderStdReviewController::class, 'candidates'])->name('workorders.std-review.parts');
        Route::patch('workorders/{workorder}/std-review/{std}/parts/{component}', [\App\Http\Controllers\Admin\WorkorderStdReviewController::class, 'update'])->name('workorders.std-review.update');
        Route::get('tdrs/{workorder_id}/machining-form', [TdrController::class, 'machiningForm'])->name('tdrs.machiningForm');
        Route::get('tdrs/{workorder_id}/passivation-form', [TdrController::class, 'passivationForm'])->name('tdrs.passivationForm');
        Route::get('tdrs/{workorder_id}/cad-form', [TdrController::class, 'cadForm'])->name('tdrs.cadForm');
        Route::get('tdrs/{workorder_id}/xylan-form', [TdrController::class, 'xylanForm'])->name('tdrs.xylanForm');
        Route::get('tdrs/{workorder_id}/spec-process', [TdrController::class, 'specProcess'])->name('tdrs.specProcess');
        Route::post('tdrs/store-processes', [TdrController::class, 'storeProcesses'])->name('tdrs.storeProcesses');
        Route::post('tdrs/store-unit-inspections', [TdrUnitInspectionController::class, 'store'])->name('tdrs.store.unit-inspections');
        Route::delete('workorder-unit-inspections/{inspection}', [TdrUnitInspectionController::class, 'destroy'])->name('workorder-unit-inspections.destroy');
        Route::get('tdrs/get-components-by-manual', [TdrController::class, 'getComponentsByManual'])->name('tdrs.get-components-by-manual');
        Route::get('tdrs/tdrForm/{id}', [TdrPrintFormController::class, 'tdrForm'])->name('tdrs.tdrForm');
        Route::get('tdrs/prlForm/{id}', [TdrPrintFormController::class, 'prlForm'])->name('tdrs.prlForm');
        Route::get('tdrs/bushingPrlForm/{id}', [TdrPrintFormController::class, 'bushingPrlForm'])->name('tdrs.bushingPrlForm');
        Route::get('tdrs/bushPrlForm/{id}', [TdrPrintFormController::class, 'bushPrlForm'])->name('tdrs.bushPrlForm');
        Route::get('tdrs/kitForm/{id}', [TdrPrintFormController::class, 'kitForm'])->name('tdrs.kitForm');
        Route::get('tdrs/{workorder}/prl-review', fn ($workorder) => redirect()->route('tdrs.prlForm', ['id' => $workorder]))
            ->name('tdrs.prl-review');
        Route::patch('workorders/{workorder}/kit-prl-crossouts/{component}', [WorkorderKitPrlCrossoutController::class, 'update'])->name('tdrs.kit-crossouts.update');
        Route::get('workorders/{workorder}/bushing-selection', [\App\Http\Controllers\Admin\WorkorderBushingSelectionController::class, 'show'])->name('workorders.bushing-selection.show');
        Route::patch('workorders/{workorder}/bushing-selection/{component}', [\App\Http\Controllers\Admin\WorkorderBushingSelectionController::class, 'update'])->name('workorders.bushing-selection.update');
        Route::get('tdrs/specProcessForm/{id}', [TdrPrintFormController::class, 'specProcessForm'])->name('tdrs.specProcessForm');
    Route::get('tdrs/specProcessFormEmp/{id}', [TdrPrintFormController::class, 'specProcessFormEmp'])->name('tdrs.specProcessFormEmp');
        Route::get('workorders/{workorder}/log-card-transfer', [\App\Http\Controllers\Admin\LogCardTransferController::class, 'sources'])->name('workorders.log-card-transfer.sources');
        Route::post('workorders/{workorder}/log-card-transfer', [\App\Http\Controllers\Admin\LogCardTransferController::class, 'store'])->name('workorders.log-card-transfer.store');
        Route::delete('workorders/{workorder}/log-card-transfer', [\App\Http\Controllers\Admin\LogCardTransferController::class, 'destroy'])->name('workorders.log-card-transfer.destroy');
        Route::post('workorders/{workorder}/part-receipt', [\App\Http\Controllers\Admin\WorkorderPartReceiptController::class, 'update'])->name('workorders.part-receipt.update');
        Route::patch('workorders/{workorder}/part-receipt/paint', [\App\Http\Controllers\Admin\WorkorderPartReceiptController::class, 'updatePaint'])->name('workorders.part-receipt.paint');
        Route::post('tdrs/update-part-field/{id}', [TdrController::class, 'updatePartField'])->name('tdrs.updatePartField');
        Route::get('scrap-reasons', [ScrapReasonController::class, 'index'])->name('scrap-reasons.index');
        Route::patch('scrap-reasons', [ScrapReasonController::class, 'update'])->name('scrap-reasons.update');
        Route::patch('tdrs/{tdr}/scrap', [TdrController::class, 'scrap'])->name('tdrs.scrap');
        Route::patch('tdrs/{tdr}/edit-scrap', [TdrController::class, 'editScrap'])->name('tdrs.edit-scrap');
        Route::patch('tdrs/{tdr}/undo-scrap', [TdrController::class, 'undoScrap'])->name('tdrs.undo-scrap');
        Route::patch('tdrs/{tdr}/scrap-parts-list', [TdrController::class, 'verifyScrapPartsList'])->name('tdrs.scrap-parts-list');

        Route::get('transfers/{workorder}', [TransferController::class, 'show'])->name('transfers.show');
        Route::get('transfers/transferForm/{id}', [TransferController::class, 'transferForm'])->name('transfers.transferForm');
        Route::get('transfers/transfersForm/{source_wo}', [TransferController::class, 'transfersForm'])->name('transfers.transfersForm');
        Route::post('transfers/create/{id}', [TransferController::class, 'create'])->name('transfers.create');
        Route::patch('transfers/{id}/sn', [TransferController::class, 'updateSn'])->name('transfers.updateSn');
        Route::patch('transfers/{id}/unit-on-po', [TransferController::class, 'updateUnitOnPo'])->name('transfers.updateUnitOnPo');
        Route::delete('transfers/delete-by-tdr/{id}', [TransferController::class, 'deleteByTdr'])->name('transfers.deleteByTdr');

    Route::delete('/manuals/{manual}/force', [ManualController::class, 'forceDestroy'])->name('manuals.force-destroy');
    Route::post('/manuals/{manual}/restore', [ManualController::class, 'restore'])->name('manuals.restore');
    Route::patch('/manuals/{manual}/additional-manuals', [ManualController::class, 'updateAdditionalManuals'])->name('manuals.additional-manuals.update');
    Route::get('/manuals/{manual}/parts-rows', [ManualController::class, 'partsRows'])->name('manuals.parts-rows');
    Route::resource('/manuals', ManualController::class);
    Route::get('/manuals/{manual}/traveler-templates', [\App\Http\Controllers\Admin\TravelerProcessTemplateController::class, 'index'])->name('manuals.traveler-templates.index');
    Route::get('/manuals/{manual}/traveler-templates/{template}/preview', [\App\Http\Controllers\Admin\TravelerProcessTemplateController::class, 'preview'])->name('manuals.traveler-templates.preview');
    Route::post('/manuals/{manual}/traveler-templates', [\App\Http\Controllers\Admin\TravelerProcessTemplateController::class, 'store'])->name('manuals.traveler-templates.store');
    Route::post('/manuals/{manual}/traveler-templates/metadata', [\App\Http\Controllers\Admin\TravelerProcessTemplateController::class, 'metadata'])->name('manuals.traveler-templates.metadata.create');
    Route::patch('/manuals/{manual}/traveler-templates/{template}/metadata', [\App\Http\Controllers\Admin\TravelerProcessTemplateController::class, 'metadata'])->name('manuals.traveler-templates.metadata');
    Route::post('/manuals/{manual}/traveler-templates/{template}/step', [\App\Http\Controllers\Admin\TravelerProcessTemplateController::class, 'step'])->name('manuals.traveler-templates.step');
    Route::put('/manuals/{manual}/traveler-templates/{template}', [\App\Http\Controllers\Admin\TravelerProcessTemplateController::class, 'update'])->name('manuals.traveler-templates.update');
    Route::post('/tdr/{tdr}/traveler-template', [\App\Http\Controllers\Admin\TravelerProcessTemplateController::class, 'apply'])->name('tdr.traveler-template.apply');
    Route::post('/manuals/{manual}/traveler-templates/{template}/images', [\App\Http\Controllers\Admin\TravelerTemplateImageController::class, 'store'])->name('manuals.traveler-templates.images.store');
    Route::post('/manuals/{manual}/traveler-templates/{template}/images/{image}', [\App\Http\Controllers\Admin\TravelerTemplateImageController::class, 'change'])->name('manuals.traveler-templates.images.change');
    Route::get('/traveler-template-images/{image}', [\App\Http\Controllers\Admin\TravelerTemplateImageController::class, 'show'])->name('traveler-template-images.show');
    Route::get('/tdr/{tdr}/traveler-template-images/{image}', [\App\Http\Controllers\Admin\TravelerTemplateImageController::class, 'tdrImage'])->name('tdr.traveler-template-images.show');

    // --- Dimension Figures (Manual settings) ---
    Route::get('/manuals/{manual}/dimension-figures', [ManualDimensionFigureController::class, 'index'])->name('manuals.dimension-figures.index');
    Route::post('/manuals/{manual}/dimension-figures/upload-image', [ManualDimensionFigureController::class, 'uploadImage'])->name('manuals.dimension-figures.upload-image');
    Route::post('/manuals/{manual}/dimension-figures', [ManualDimensionFigureController::class, 'store'])->name('manuals.dimension-figures.store');
    Route::patch('/dimension-figures/{manualDimensionFigure}', [ManualDimensionFigureController::class, 'update'])->name('dimension-figures.update');
    Route::delete('/dimension-figures/{manualDimensionFigure}', [ManualDimensionFigureController::class, 'destroy'])->name('dimension-figures.destroy');

    // --- Dimension Points ---
    Route::post('/dimension-figures/{manualDimensionFigure}/points', [ManualDimensionPointController::class, 'store'])->name('dimension-figures.points.store');
    Route::patch('/dimension-points/{manualDimensionPoint}', [ManualDimensionPointController::class, 'update'])->name('dimension-points.update');
    Route::delete('/dimension-points/{manualDimensionPoint}', [ManualDimensionPointController::class, 'destroy'])->name('dimension-points.destroy');
    Route::post('/manuals/{manual}/dimension-points/cleanup', [ManualDimensionPointController::class, 'cleanupUnattached'])->name('manuals.dimension-points.cleanup');

    // --- Inspection Components ---
    Route::get('/manuals/{manual}/inspection-components', [ManualInspectionComponentController::class, 'index'])->name('manuals.inspection-components.index');
    Route::get('/manuals/{manual}/inspection-components/component-search', [ManualInspectionComponentController::class, 'componentSearch'])->name('manuals.inspection-components.component-search');
    Route::post('/manuals/{manual}/inspection-components', [ManualInspectionComponentController::class, 'store'])->name('manuals.inspection-components.store');
    Route::post('/manuals/{manual}/inspection-components/reorder', [ManualInspectionComponentController::class, 'reorder'])->name('manuals.inspection-components.reorder');
    Route::patch('/inspection-components/{manualInspectionComponent}', [ManualInspectionComponentController::class, 'update'])->name('inspection-components.update');
    Route::delete('/inspection-components/{manualInspectionComponent}', [ManualInspectionComponentController::class, 'destroy'])->name('inspection-components.destroy');
    Route::post('/inspection-components/{manualInspectionComponent}/variants', [ManualInspectionComponentController::class, 'storeVariant'])->name('inspection-components.variants.store');
    Route::delete('/inspection-component-variants/{manualInspectionComponentVariant}', [ManualInspectionComponentController::class, 'destroyVariant'])->name('inspection-component-variants.destroy');

    // --- Parameters ---
    Route::get('/manuals/{manual}/log-card-order', [\App\Http\Controllers\Admin\ManualLogCardOrderController::class, 'index'])->name('manuals.log-card-order');
    Route::post('/manuals/{manual}/log-card-order/preview', [\App\Http\Controllers\Admin\ManualLogCardOrderController::class, 'preview'])->name('manuals.log-card-order.preview');
    Route::put('/manuals/{manual}/log-card-order', [\App\Http\Controllers\Admin\ManualLogCardOrderController::class, 'update'])->name('manuals.log-card-order.update');
    Route::get('/manuals/{manual}/parameters', [ManualParameterController::class, 'index'])->name('manuals.parameters.index');
    Route::post('/dimension-points/{manualDimensionPoint}/parameters', [ManualParameterController::class, 'store'])->name('dimension-points.parameters.store');
    Route::post('/dimension-points/{manualDimensionPoint}/copy-from/{sourcePoint}', [ManualParameterController::class, 'copyPointSetup'])->name('dimension-points.copy-from');
    Route::patch('/parameters/{manualParameter}', [ManualParameterController::class, 'update'])->name('parameters.update');
    Route::delete('/parameters/{manualParameter}', [ManualParameterController::class, 'destroy'])->name('parameters.destroy');
    Route::delete('/parameters/{manualParameter}/points/{manualDimensionPoint}', [ManualParameterController::class, 'detachPoint'])->name('parameters.points.detach');

    // --- Parameter Codes ---
    Route::post('/parameters/{manualParameter}/codes', [ManualParameterController::class, 'storeCode'])->name('parameters.codes.store');
    Route::delete('/parameter-codes/{manualParameterCode}', [ManualParameterController::class, 'destroyCode'])->name('parameter-codes.destroy');

    // --- Parameter Repair Rules ---
    Route::post('/parameters/{manualParameter}/rules', [ManualParameterController::class, 'storeRule'])->name('parameters.rules.store');
    Route::post('/parameters/{manualParameter}/standard-rules', [ManualParameterController::class, 'standardRules'])->name('parameters.standard-rules');
    Route::patch('/parameter-rules/{manualParameterRepairRule}', [ManualParameterController::class, 'updateRule'])->name('parameter-rules.update');
    Route::delete('/parameter-rules/{manualParameterRepairRule}', [ManualParameterController::class, 'destroyRule'])->name('parameter-rules.destroy');

    // --- Process Documents (per process in a point rule: documents -> pages -> elements) ---
    Route::get('/rule-processes/{manualParameterRuleProcess}/documents', [ProcessDocumentController::class, 'index'])->name('rule-processes.documents.index');
    Route::post('/rule-processes/{manualParameterRuleProcess}/documents', [ProcessDocumentController::class, 'storeDocument'])->name('rule-processes.documents.store');
    Route::post('/rule-processes/{manualParameterRuleProcess}/documents/attach-existing', [ProcessDocumentController::class, 'attachExisting'])->name('rule-processes.documents.attach-existing');
    Route::get('/manuals/{manual}/process-documents', [ProcessDocumentController::class, 'manualDocuments'])->name('manuals.process-documents.index');
    Route::get('/manuals/{manual}/documents', [ProcessDocumentController::class, 'indexManual'])->name('manuals.documents.index');
    Route::post('/manuals/{manual}/documents', [ProcessDocumentController::class, 'storeManualDocument'])->name('manuals.documents.store');
    Route::get('/workorders/{workorder}/fc-document', [ProcessDocumentController::class, 'fcDocumentView'])->name('workorders.fc-document');
    Route::post('/workorders/{workorder}/torque-values', [ProcessDocumentController::class, 'saveTorqueValues'])->name('workorders.torque-values.save');
    // Start/Finish (master-rule phase) process documents
    Route::get('/phase-rule-processes/{masterRulePhaseRuleProcess}/documents', [ProcessDocumentController::class, 'indexPhase'])->name('phase-rule-processes.documents.index');
    Route::post('/phase-rule-processes/{masterRulePhaseRuleProcess}/documents', [ProcessDocumentController::class, 'storePhaseDocument'])->name('phase-rule-processes.documents.store');
    Route::post('/phase-rule-processes/{masterRulePhaseRuleProcess}/documents/attach-existing', [ProcessDocumentController::class, 'attachExistingPhase'])->name('phase-rule-processes.documents.attach-existing');
    // Part-level (inspection component) documents — EC dimensions sheet
    Route::get('/inspection-components/{manualInspectionComponent}/document-tree', [ProcessDocumentController::class, 'documentTree'])->name('inspection-components.document-tree');
    Route::get('/inspection-components/{manualInspectionComponent}/bushing-sketch-image', [ProcessDocumentController::class, 'bushingSketchImage'])->name('inspection-components.bushing-sketch-image');
    Route::get('/workorders/{workorder}/inspection-components/{manualInspectionComponent}/bushing-sketch-view', [ProcessDocumentController::class, 'bushingSketchView'])->name('inspection-components.bushing-sketch-view');
    Route::patch('/process-documents/{processDocument}', [ProcessDocumentController::class, 'updateDocument'])->name('process-documents.update');
    Route::delete('/process-documents/{processDocument}', [ProcessDocumentController::class, 'destroyDocument'])->name('process-documents.destroy');
    // generate concrete PDF for a WO (2c.1)
    Route::post('/workorders/{workorder}/process-documents/{processDocument}/generate', [ProcessDocumentController::class, 'generate'])->name('process-documents.generate');
    // browser view of the document for a WO (Part Processes tab, print-only)
    Route::get('/workorders/{workorder}/process-documents/{processDocument}/view', [ProcessDocumentController::class, 'view'])->name('process-documents.view');
    // pages
    Route::post('/process-documents/{processDocument}/pages', [ProcessDocumentController::class, 'storePage'])->name('process-documents.pages.store');
    Route::post('/process-document-pages/{processDocumentPage}/image', [ProcessDocumentController::class, 'uploadPageImage'])->name('process-document-pages.image');
    Route::patch('/process-document-pages/{processDocumentPage}', [ProcessDocumentController::class, 'updatePage'])->name('process-document-pages.update');
    Route::delete('/process-document-pages/{processDocumentPage}', [ProcessDocumentController::class, 'destroyPage'])->name('process-document-pages.destroy');
    // elements
    Route::post('/process-document-pages/{processDocumentPage}/elements', [ProcessDocumentController::class, 'storeElement'])->name('process-document-pages.elements.store');
    Route::patch('/process-document-elements/{processDocumentElement}', [ProcessDocumentController::class, 'updateElement'])->name('process-document-elements.update');
    Route::delete('/process-document-elements/{processDocumentElement}', [ProcessDocumentController::class, 'destroyElement'])->name('process-document-elements.destroy');

    // --- Master Rules (repair plan per part) ---
    Route::get('/inspection-components/{manualInspectionComponent}/master-rule', [MasterRuleController::class, 'show'])->name('inspection-components.master-rule.show');
    Route::post('/master-rules/{masterRule}/phase-rules', [MasterRuleController::class, 'storePhaseRule'])->name('master-rules.phase-rules.store');
    Route::patch('/master-rule-phase-rules/{masterRulePhaseRule}', [MasterRuleController::class, 'updatePhaseRule'])->name('master-rule-phase-rules.update');
    Route::delete('/master-rule-phase-rules/{masterRulePhaseRule}', [MasterRuleController::class, 'destroyPhaseRule'])->name('master-rule-phase-rules.destroy');

    // --- Repair Steps (per parameter) ---
    Route::get('/parameters/{manualParameter}/repair-steps', [ManualRepairStepController::class, 'index'])->name('parameters.repair-steps.index');
    Route::post('/parameters/{manualParameter}/repair-steps', [ManualRepairStepController::class, 'store'])->name('parameters.repair-steps.store');
    Route::patch('/repair-steps/{manualRepairStep}', [ManualRepairStepController::class, 'update'])->name('repair-steps.update');
    Route::delete('/repair-steps/{manualRepairStep}', [ManualRepairStepController::class, 'destroy'])->name('repair-steps.destroy');

    // Fits & Clearances — explicit OD↔ID pairs
    Route::get('/manuals/{manual}/fits', [ManualFitController::class, 'index'])->name('manuals.fits.index');
    Route::get('/manuals/{manual}/fits-report', [ManualFitController::class, 'report'])->name('manuals.fits.report');
    Route::post('/manuals/{manual}/fits', [ManualFitController::class, 'store'])->name('manuals.fits.store');
    Route::post('/manuals/{manual}/fits/detect', [ManualFitController::class, 'detect'])->name('manuals.fits.detect');
    Route::patch('/fits/{manualFit}', [ManualFitController::class, 'update'])->name('fits.update');
    Route::delete('/fits/{manualFit}', [ManualFitController::class, 'destroy'])->name('fits.destroy');

    // --- Repair Procedures ---
    Route::get('/manuals/{manual}/repair-procedures', [ManualRepairProcedureController::class, 'index'])->name('manuals.repair-procedures.index');
    Route::post('/manuals/{manual}/repair-procedures', [ManualRepairProcedureController::class, 'store'])->name('manuals.repair-procedures.store');
    Route::patch('/repair-procedures/{manualRepairProcedure}', [ManualRepairProcedureController::class, 'update'])->name('repair-procedures.update');
    Route::delete('/repair-procedures/{manualRepairProcedure}', [ManualRepairProcedureController::class, 'destroy'])->name('repair-procedures.destroy');
    Route::post('/repair-procedures/{manualRepairProcedure}/steps', [ManualRepairProcedureController::class, 'storeStep'])->name('repair-procedures.steps.store');
    Route::patch('/repair-procedure-steps/{manualRepairProcedureStep}', [ManualRepairProcedureController::class, 'updateStep'])->name('repair-procedure-steps.update');
    Route::delete('/repair-procedure-steps/{manualRepairProcedureStep}', [ManualRepairProcedureController::class, 'destroyStep'])->name('repair-procedure-steps.destroy');
    Route::post('/repair-procedures/{manualRepairProcedure}/reorder-steps', [ManualRepairProcedureController::class, 'reorderSteps'])->name('repair-procedures.steps.reorder');

    // --- WO Measurements ---
    Route::get('/workorders/{workorder}/measurements/fc-table', [WoMeasurementController::class, 'fcTable'])->name('workorders.measurements.fc-table');
    Route::get('/workorders/{workorder}/measurements/required-bushings', [WoMeasurementController::class, 'requiredBushings'])->name('workorders.measurements.required-bushings');
    Route::get('/workorders/{workorder}/measurements/final-fit-report', [WoMeasurementController::class, 'finalFitReport'])->name('workorders.measurements.final-fit-report');
    Route::get('/workorders/{workorder}/measurements/data', [WoMeasurementController::class, 'data'])->name('workorders.measurements.data');
    Route::post('/workorders/{workorder}/measurements', [WoMeasurementController::class, 'store'])->name('workorders.measurements.store');
    Route::patch('/measurements/{woMeasurement}', [WoMeasurementController::class, 'update'])->name('measurements.update');
    Route::delete('/measurements/{woMeasurement}', [WoMeasurementController::class, 'destroy'])->name('measurements.destroy');
    Route::post('/workorders/{workorder}/tdr-from-measurement', [WoMeasurementController::class, 'createTdrFromMeasurement'])->name('workorders.tdr-from-measurement');
    Route::post('/workorders/{workorder}/revert-part-tdr', [WoMeasurementController::class, 'revertPartTdr'])->name('workorders.revert-part-tdr');
    Route::post('/workorders/{workorder}/update-part-processes', [WoMeasurementController::class, 'updatePartProcesses'])->name('workorders.update-part-processes');
    Route::post('/workorders/{workorder}/update-part-processes/preview', [WoMeasurementController::class, 'previewPartProcesses'])->name('workorders.update-part-processes.preview');
    Route::post('/workorders/{workorder}/gate/evaluate', [WoMeasurementController::class, 'gateEvaluate'])->name('workorders.gate.evaluate');
    Route::post('/workorders/{workorder}/gate/apply', [WoMeasurementController::class, 'gateApply'])->name('workorders.gate.apply');
    Route::get('/workorders/{workorder}/component-by-ipl', [WoMeasurementController::class, 'componentByIpl'])->name('workorders.component-by-ipl');
    Route::get('/ec', [EcController::class, 'index'])
        ->middleware('can:ec.access')
        ->name('ec.index');
    Route::prefix('ec/check')->name('ec.check.')->middleware('can:ec.access')->group(function () {
        Route::get('/', [\App\Http\Controllers\Admin\EcCheckController::class, 'index'])->name('index');
        Route::post('/apply', [\App\Http\Controllers\Admin\EcCheckController::class, 'apply'])->name('apply');
        Route::post('/legacy/{entry}', [\App\Http\Controllers\Admin\EcCheckController::class, 'reviewLegacy'])
            ->whereNumber('entry')->name('legacy');
        Route::post('/excel', [\App\Http\Controllers\Admin\EcCheckController::class, 'excel'])->name('excel');
    });
    if (app()->environment('local', 'testing')) {
        Route::get('/library/check-ec', fn () => redirect()->route('ec.check.index', request()->only('source')))
            ->middleware('can:ec.access');
    }
    Route::prefix('ec/register')->name('ec.register.')->middleware('can:ec.access')->group(function () {
        Route::get('/', [\App\Http\Controllers\Admin\EcRegisterController::class, 'index'])->name('index');
        Route::get('/create', [\App\Http\Controllers\Admin\EcRegisterController::class, 'create'])->name('create');
        Route::get('/workorders', [\App\Http\Controllers\Admin\EcRegisterController::class, 'workorders'])->name('workorders');
        Route::get('/workorder-preview', [\App\Http\Controllers\Admin\EcRegisterController::class, 'workorderPreview'])->name('workorder-preview');
        Route::get('/column-values', [\App\Http\Controllers\Admin\EcRegisterController::class, 'columnValues'])->name('column-values');
        Route::patch('/approval-presets', [\App\Http\Controllers\Admin\EcRegisterController::class, 'updateApprovalPresets'])->name('approval-presets.update');
        Route::get('/export', [\App\Http\Controllers\Admin\EcRegisterController::class, 'export'])->name('export');
        Route::post('/', [\App\Http\Controllers\Admin\EcRegisterController::class, 'store'])->name('store');
        Route::get('/{entry}', [\App\Http\Controllers\Admin\EcRegisterController::class, 'edit'])->whereNumber('entry')->name('edit');
        Route::get('/{entry}/part-processes/{tdr?}', [\App\Http\Controllers\Admin\EcRegisterController::class, 'partProcesses'])
            ->whereNumber(['entry', 'tdr'])->name('part-processes');
        Route::get('/{entry}/library', [\App\Http\Controllers\Admin\EcRegisterController::class, 'library'])
            ->whereNumber('entry')->name('library');
        Route::get('/{entry}/row', [\App\Http\Controllers\Admin\EcRegisterController::class, 'row'])
            ->whereNumber('entry')->name('row');
        Route::post('/{entry}/scrap', [\App\Http\Controllers\Admin\EcRegisterController::class, 'scrap'])->whereNumber('entry')->name('scrap');
        Route::post('/{entry}/correct-oem', \App\Http\Controllers\Admin\EcOemCorrectionController::class)
            ->whereNumber('entry')->name('correct-oem');
        Route::patch('/{entry}', [\App\Http\Controllers\Admin\EcRegisterController::class, 'update'])->whereNumber('entry')->name('update');
        Route::delete('/{entry}', [\App\Http\Controllers\Admin\EcRegisterController::class, 'destroy'])->whereNumber('entry')->name('destroy');
        Route::get('/{entry}/revisions', [\App\Http\Controllers\Admin\EcRegisterRevisionController::class, 'index'])
            ->whereNumber('entry')->name('revisions.index');
        Route::post('/{entry}/revisions', [\App\Http\Controllers\Admin\EcRegisterRevisionController::class, 'save'])
            ->whereNumber('entry')->name('revisions.store');
        Route::patch('/{entry}/revisions/{revision}', [\App\Http\Controllers\Admin\EcRegisterRevisionController::class, 'save'])
            ->whereNumber(['entry', 'revision'])->name('revisions.update');
        Route::delete('/{entry}/revisions/{revision}', [\App\Http\Controllers\Admin\EcRegisterRevisionController::class, 'destroy'])
            ->whereNumber(['entry', 'revision'])->name('revisions.destroy');
        Route::patch('/{entry}/revisions/{revision}/documents/{document}', [\App\Http\Controllers\Admin\EcRegisterController::class, 'updateDocument'])
            ->whereNumber(['entry', 'revision', 'document'])->name('revisions.documents.update');
        Route::delete('/{entry}/revisions/{revision}/documents/{document}', [\App\Http\Controllers\Admin\EcRegisterRevisionController::class, 'destroyDocument'])
            ->whereNumber(['entry', 'revision', 'document'])->name('revisions.documents.destroy');
        Route::post('/{entry}/documents', [\App\Http\Controllers\Admin\EcRegisterController::class, 'upload'])
            ->whereNumber('entry')->name('upload');
        Route::patch('/{entry}/documents/{document}/category', [\App\Http\Controllers\Admin\EcRegisterController::class, 'categorizeDocument'])
            ->whereNumber(['entry', 'document'])->name('documents.category');
        Route::patch('/{entry}/documents/{document}', [\App\Http\Controllers\Admin\EcRegisterController::class, 'updateDocument'])
            ->whereNumber(['entry', 'document'])->name('documents.update');
        Route::delete('/{entry}/documents/{document}', [\App\Http\Controllers\Admin\EcRegisterController::class, 'destroyDocument'])
            ->whereNumber(['entry', 'document'])->name('documents.destroy');
    });
    Route::patch('/ec/{tdrProcess}/concession', [EcController::class, 'updateConcession'])
        ->middleware('can:ec.access')
        ->name('ec.concession.update');
    Route::resource('/conditions',  ConditionController::class);
    Route::resource('/materials',  MaterialController::class);
    Route::patch('/materials/{material}/inline', [MaterialController::class, 'inlineUpdate'])->name('materials.inline');


        Route::get('trainings/show-all', [TrainingController::class, 'showAll'])->name('trainings.showAll');
        Route::post('trainings/matrix-rows', [TrainingController::class, 'matrixRowStore'])->name('trainings.matrixRows.store');
        Route::patch('trainings/matrix-rows/{row}', [TrainingController::class, 'matrixRowUpdate'])->name('trainings.matrixRows.update');
        Route::delete('trainings/matrix-rows/{row}', [TrainingController::class, 'matrixRowDestroy'])->name('trainings.matrixRows.destroy');
        Route::post('trainings/matrix-rows/{row}/move', [TrainingController::class, 'matrixRowMove'])->name('trainings.matrixRows.move');
        Route::post('trainings/matrix-categories/{category}/move', [TrainingController::class, 'matrixCategoryMove'])->name('trainings.matrixCategories.move');
        Route::post('trainings/matrix-rows/{row}/toggle-active', [TrainingController::class, 'matrixRowToggleActive'])->name('trainings.matrixRows.toggleActive');
        Route::post('trainings/matrix-personnel', [TrainingController::class, 'matrixPersonnelUpdate'])->name('trainings.matrixPersonnel.update');
        Route::post('trainings/matrix-course-date', [TrainingController::class, 'matrixCourseDateStore'])->name('trainings.matrixCourseDate.store');
        Route::post('trainings/matrix-legacy', [TrainingController::class, 'matrixLegacyStore'])->name('trainings.matrixLegacy.store');
        Route::post('trainings/matrix-legacy-remove', [TrainingController::class, 'matrixLegacyRemove'])->name('trainings.matrixLegacy.remove');
        Route::post('trainings/{id}/approve', [TrainingController::class, 'approve'])->name('trainings.approve');
        Route::post('trainings/{id}/unapprove', [TrainingController::class, 'unapprove'])->name('trainings.unapprove');
        Route::post('trainings/approve-unit', [TrainingController::class, 'approveUnit'])->name('trainings.approveUnit');
        Route::get('trainings/matrix-pair-history', [TrainingController::class, 'matrixPairHistory'])->name('trainings.matrixPairHistory');
        Route::get('trainings/form112/{id}', [TrainingController::class, 'showForm112'])->name('trainings.form112');
        Route::get('trainings/form132/{id}', [TrainingController::class, 'showForm132'])->name('trainings.form132');
        Route::post('/trainings/createTraining', [TrainingController::class, 'createTraining'])->name('trainings.createTraining');
        Route::post('/trainings/updateToToday', [TrainingController::class, 'updateToToday'])->name('trainings.updateToToday');
        Route::post('/trainings/delete-all', [TrainingController::class, 'deleteAll'])->name('trainings.deleteAll');
        Route::get('/trainings/week-calendar', [TrainingController::class, 'weekCalendar'])->name('trainings.weekCalendar');
        Route::post('/trainings/week-availability', [TrainingController::class, 'weekAvailability'])->name('trainings.weekAvailability');
        Route::post('/trainings/exists', [TrainingController::class, 'exists'])->name('trainings.exists');
        Route::resource('/trainings', TrainingController::class)->except(['show', 'edit']);


    // Components CSV routes - must be before resource route
    Route::post('/components/upload-csv', [ComponentController::class, 'uploadCsv'])->name('components.upload-csv');
    Route::get('/components/download-csv-template', [ComponentController::class, 'downloadCsvTemplate'])->name('components.download-csv-template');

    // Components editing from inspection
    Route::post('/components/{component}/bushing-documents', [\App\Http\Controllers\Admin\BushingAttachmentController::class, 'store'])->name('components.bushing-documents.store');
    Route::get('/components/{component}/bushing-documents/{media}', [\App\Http\Controllers\Admin\BushingAttachmentController::class, 'show'])->name('components.bushing-documents.show');
    Route::get('/components/{component}/json', [ComponentController::class, 'showJson'])->name('components.showJson');
    Route::patch('/components/{component}/flags', [ComponentController::class, 'updateFlags'])->name('components.updateFlags');
    Route::patch('/components/{component}/eff-code', [ComponentController::class, 'updateEffCode'])->name('components.updateEffCode');
    Route::patch('/manuals/{manual}/part-flag-locks', [\App\Http\Controllers\Admin\ManualPartFlagLockController::class, 'update'])->name('manuals.part-flag-locks.update');
    Route::delete('/components/{component}/image/{media}', [ComponentController::class, 'destroyImage'])->name('components.image.destroy');
    Route::patch('/manuals/{manual}/components/kit-prl-choice-group', [ComponentController::class, 'updateKitPrlChoiceGroup'])->name('manuals.components.kit-prl-choice-group');
    Route::post('/manuals/{manual}/part-groups', [ManualPartGroupController::class, 'store'])->name('manuals.part-groups.store');
    Route::put('/manuals/{manual}/part-groups/{partGroup}', [ManualPartGroupController::class, 'update'])->name('manuals.part-groups.update');
    Route::delete('/manuals/{manual}/part-groups/{partGroup}', [ManualPartGroupController::class, 'destroy'])->name('manuals.part-groups.destroy');
    Route::patch('/workorders/{workorder}/part-groups/{partGroup}/selection', [WorkorderPartGroupSelectionController::class, 'update'])->name('workorders.part-groups.selection.update');
    Route::get('/workorders/{workorder}/assy-configuration', [WorkorderAssyConfigurationController::class, 'index'])->name('workorders.assy-configuration.index');
    Route::patch('/workorders/{workorder}/assy-configuration', [WorkorderAssyConfigurationController::class, 'update'])->name('workorders.assy-configuration.update');
    Route::post('/components/{component}/update-from-inspection', [ComponentController::class, 'updateFromInspection'])->name('components.updateFromInspection');

    Route::patch('/components/{component}/single', [ComponentController::class, 'updateSingle'])->name('components.updateSingle');
    Route::resource('/components', ComponentController::class);
    Route::post('/processes', [ProcessController::class, 'store'])->name('processes.store');
    Route::patch('/process-names/{processName}/scope', [ProcessController::class, 'updateScope'])->name('process-names.update-scope');
    Route::resource('/tdr-processes',TdrProcessController::class);
    Route::patch('/manual_processes/{manual_process}/requirements', [ManualProcessController::class, 'updateRequirements'])->name('manual_processes.update-requirements');
    Route::put('/manual_processes/{manual_process}', [ManualProcessController::class, 'update'])->name('manual_processes.update');
    Route::patch('/manual_processes/{manual_process}', [ManualProcessController::class, 'update']);
    Route::get('/manual_processes/{manualProcess}/deletion-impact', [ManualProcessController::class, 'deletionImpact'])->name('manual_processes.deletion-impact');
    Route::get('/manuals/{manual}/process-archive', [ManualProcessController::class, 'archive'])->name('manual_processes.archive');
    Route::post('/manual_processes/{id}/restore', [ManualProcessController::class, 'restore'])->name('manual_processes.restore');
    Route::get('/manual_processes/{id}/history', [ManualProcessController::class, 'history'])->name('manual_processes.history');
    Route::delete('/manual_processes/{manual_process}', [ManualProcessController::class, 'destroy'])->name('manual_processes.destroy');
    Route::post('manuals/{manual}/process-name-locks/{processName}', [ManualProcessLockController::class, 'lockProcessName'])->name('manuals.process-name-locks.lock');
    Route::delete('manuals/{manual}/process-name-locks/{processName}', [ManualProcessLockController::class, 'unlockProcessName'])->name('manuals.process-name-locks.unlock');
    Route::post('manuals/{manual}/manual-process-locks/{manualProcess}', [ManualProcessLockController::class, 'lockManualProcess'])->name('manuals.manual-process-locks.lock');
    Route::delete('manuals/{manual}/manual-process-locks/{manualProcess}', [ManualProcessLockController::class, 'unlockManualProcess'])->name('manuals.manual-process-locks.unlock');
    Route::post('manuals/{manual}/part-lock', [ManualPartLockController::class, 'lock'])->name('manuals.part-lock.lock');
    Route::delete('manuals/{manual}/part-lock', [ManualPartLockController::class, 'unlock'])->name('manuals.part-lock.unlock');


    Route::resource('/log_card', LogCardController::class)->except(['create', 'edit', 'show']);
    Route::patch('/log_card/{log_card}/inline-field', [LogCardController::class, 'updateInlineField'])->name('log_card.inline_field.update');



    Route::resource('/customers',  CustomerController::class);
    Route::middleware('can:feature.library.work_stages')->group(function () {
        Route::patch('/tasks/{task}/archive', [TaskController::class, 'archive'])->name('tasks.archive');
        Route::patch('/tasks/{task}/restore', [TaskController::class, 'restore'])->name('tasks.restore');
        Route::resource('/tasks', TaskController::class)->only(['index', 'store', 'update', 'destroy']);
        Route::resource('/general-tasks', GeneralTaskController::class)->only(['index', 'store', 'update', 'destroy']);
        Route::resource('/library/work-stages', LibraryWorkStageController::class)
            ->parameters(['work-stages' => 'workStage'])->names('library.work-stages')
            ->only(['index', 'store', 'update', 'destroy']);
    });
    Route::resource('/library/countries', LibraryCountryController::class)
        ->names('library.countries')
        ->except(['create', 'edit', 'show']);
    Route::resource('/library/type-of-business', LibraryMarketingCompanyTypeController::class)
        ->parameters(['type-of-business' => 'companyType'])
        ->names('library.type-of-business')
        ->except(['create', 'edit', 'show']);
    Route::get('/library/traveler-notes/options', [\App\Http\Controllers\Admin\TravelerNoteTemplateController::class, 'options'])
        ->name('library.traveler-notes.options');
    Route::resource('/library/traveler-notes', \App\Http\Controllers\Admin\TravelerNoteTemplateController::class)
        ->parameters(['traveler-notes' => 'travelerNote'])->names('library.traveler-notes')
        ->only(['index', 'store', 'update', 'destroy']);
    Route::resource('/library/units', LibraryUnitController::class)
        ->names('library.units')
        ->except(['create', 'edit', 'show']);

    Route::post('/units', [UnitController::class, 'store'])->name('units.store');
    Route::get('/units/{manualId}', [UnitController::class, 'show'])->name('units.show');
    Route::post('/units/{manualId}', [UnitController::class, 'update'])->name('units.update');
    Route::delete('/units/{unit}/single', [UnitController::class, 'destroySingle'])->name('units.destroySingle');
    Route::patch('/units/{unit}/single', [UnitController::class, 'updateSingle'])->name('units.updateSingle');
    Route::patch('/units/{unit}/assign-manual', [UnitController::class, 'assignManual'])->name('units.assignManual');

    Route::get('wo_bushings/partial/{workorder_id}', [WoBushingController::class, 'partial'])->name('wo_bushings.partial');
    Route::resource('/wo_bushings', WoBushingController::class)->except(['create']);
    Route::get('/wo_bushings/create/{id}', [WoBushingController::class, 'create'])->name('wo_bushings.create');
    Route::post('/wo_bushings/get-bushings-from-manual', [WoBushingController::class, 'getBushingsFromManual'])->name('wo_bushings.getBushingsFromManual');
    Route::post('/wo_bushings/{woBushing}/batches', [WoBushingController::class, 'createBatch'])->name('wo_bushings.batches.create');
    Route::post('/wo_bushings/{woBushing}/batches/ungroup', [WoBushingController::class, 'ungroupBatch'])->name('wo_bushings.batches.ungroup');
    Route::post('/wo_bushings/{woBushing}/batches/split', [WoBushingController::class, 'splitBatch'])->name('wo_bushings.batches.split');
    Route::post('/wo_bushings/{woBushing}/batches/append-process', [WoBushingController::class, 'appendBatchProcess'])
        ->name('wo_bushings.batches.append-process');

    Route::get('processes/create/{manual_id}', [ProcessController::class, 'create'])->name('processes.create');
    Route::get('/get-processes', [ProcessController::class, 'getProcesses'])->name('processes.getProcesses');

    Route::patch('/wo-bushing-processes/{woBushingProcess}/repair-order', [MainController::class, 'updateWoBushingProcessRepairOrder'])->name('wo_bushing_processes.updateRepairOrder');
    Route::patch('/wo-bushing-processes/{woBushingProcess}/dates', [MainController::class, 'updateWoBushingProcessDate'])->name('wo_bushing_processes.updateDate');
    Route::patch('/wo-bushing-batches/{woBushingBatch}/repair-order', [MainController::class, 'updateWoBushingBatchRepairOrder'])->name('wo_bushing_batches.updateRepairOrder');
    Route::patch('/wo-bushing-batches/{woBushingBatch}/dates', [MainController::class, 'updateWoBushingBatchDate'])->name('wo_bushing_batches.updateDate');

    // TODO(tdr-refactor): Remove legacy tdrprocesses vendor-tracking endpoints after all STD and traveler writes have dedicated controllers.
    Route::patch('/tdr-processes/{tdrProcess}/dates', [TdrProcessController::class, 'updateDate'])->name('tdrprocesses.updateDate');
    Route::patch('/workorder-std-processes/{stdProcess}/dates', [WorkorderStdProcessController::class, 'updateDate'])->name('workorder_std_processes.updateDate');
    Route::patch('/workorder-std-processes/{stdProcess}/repair-order', [WorkorderStdProcessController::class, 'updateRepairOrder'])->name('workorder_std_processes.updateRepairOrder');
    Route::patch('/workorder-std-processes/{stdProcess}/ignore-row', [WorkorderStdProcessController::class, 'updateIgnoreRow'])->name('workorder_std_processes.updateIgnoreRow');
    Route::patch('/tdrs/{tdr}/traveler-group/dates', [TdrProcessController::class, 'updateTravelerGroupDates'])->name('tdrprocesses.updateTravelerGroupDates');
    Route::patch('/tdrs/{tdr}/traveler-group/repair-order', [MainController::class, 'updateTravelerGroupRepairOrder'])->name('tdrprocesses.updateTravelerGroupRepairOrder');
    Route::patch('/tdr-processes/{tdrProcess}/repair-order', [MainController::class, 'updateRepairOrder'])->name('tdrprocesses.updateRepairOrder');
    Route::patch('/tdr-processes/{tdrProcess}/ignore-row', [MainController::class, 'updateIgnoreRow'])->name('tdrprocesses.updateIgnoreRow');

    Route::get('/extra_processes/create/{id}', [ExtraProcessController::class, 'create'])->name('extra_process.create');
    Route::get('/extra_processes/partial/{workorder_id}', [ExtraProcessController::class, 'extraProcessesPartial'])->name('extra_processes.partial');
    Route::get('/extra_processes/{id}/form/{processNameId}', [ExtraProcessController::class, 'showForm'])->name('extra_processes.show_form');
    Route::get('/extra_processes/{id}/group-forms/{processNameId}', [ExtraProcessController::class, 'showGroupForms'])->name('extra_processes.show_group_forms');
    Route::post('/extra_processes', [ExtraProcessController::class, 'store'])->name('extra_processes.store');
    Route::put('/extra_processes/{extra_process}', [ExtraProcessController::class, 'update'])->name('extra_processes.update');

    Route::post('/vendors', [VendorController::class, 'store'])->name('vendors.store');
    Route::get('/vendors/{vendor}', [VendorController::class, 'show'])->name('vendors.show');
    Route::patch('/vendors/{vendor}/meta', [VendorController::class, 'updateMeta'])->name('vendors.meta.update');
    Route::post('/vendors/{vendor}/media', [VendorController::class, 'uploadMedia'])->name('vendors.media.upload');
    Route::delete('/vendors/{vendor}/media/{media}', [VendorController::class, 'destroyMedia'])->name('vendors.media.destroy');
    Route::get('/vendors/{vendor}/media/{media}', [VendorController::class, 'showMedia'])->name('vendors.media.show');
    Route::get('/process-vendor', [\App\Http\Controllers\Admin\ProcessVendorController::class, 'index'])->name('process-vendor.index');
    Route::get('/process-vendor/queue', [\App\Http\Controllers\Admin\ProcessVendorController::class, 'queue'])->name('process-vendor.queue');
    Route::post('/process-vendor/refresh', [\App\Http\Controllers\Admin\ProcessVendorController::class, 'refresh'])->name('process-vendor.refresh');
    Route::post('/process-vendor/preferences', [\App\Http\Controllers\Admin\ProcessVendorController::class, 'preferences'])->name('process-vendor.preferences');
    Route::post('/process-vendor/check', [\App\Http\Controllers\Admin\ProcessVendorController::class, 'check'])->name('process-vendor.check');
    Route::post('/process-vendor/orders', [\App\Http\Controllers\Admin\ProcessVendorController::class, 'store'])->name('process-vendor.orders.store');
    Route::get('/process-vendor/orders', [\App\Http\Controllers\Admin\ProcessVendorController::class, 'orders'])->name('process-vendor.orders.index');
    Route::get('/process-vendor/orders/{order}', [\App\Http\Controllers\Admin\ProcessVendorController::class, 'show'])->name('process-vendor.orders.show');
    Route::post('/process-vendor/orders/{order}/cancel', [\App\Http\Controllers\Admin\ProcessVendorController::class, 'cancel'])->name('process-vendor.orders.cancel');

    Route::get('/vendor-tracking', [VendorTrackingController::class, 'index'])->name('vendor-tracking.index');
    Route::get('/vendor-tracking/export', [VendorTrackingController::class, 'export'])->name('vendor-tracking.export');
    Route::patch('/vendor-tracking/row', [VendorTrackingController::class, 'updateRow'])->name('vendor-tracking.row.update');
    Route::get('/vendor-tracking/quantum-ro-lines/recent', [VendorTrackingController::class, 'recentQuantumRoLines'])->name('vendor-tracking.quantum-lines.recent');
    Route::get('/vendor-tracking/quantum-ro-lines/find-workorder', [VendorTrackingController::class, 'findQuantumRoLineByWorkorder'])->name('vendor-tracking.quantum-lines.find-workorder');
    Route::patch('/vendor-tracking/quantum-ro-lines/{quantumRoLine}/restore', [VendorTrackingController::class, 'restoreQuantumRoLine'])->name('vendor-tracking.quantum-lines.restore');
    Route::patch('/vendor-tracking/quantum-ro-lines/{quantumRoLine}/dismiss', [VendorTrackingController::class, 'dismissQuantumRoLine'])->name('vendor-tracking.quantum-lines.dismiss');
    Route::get('/vendor-tracking/quantum-ro-lines/{quantumRoLine}/rebind-traveler', [VendorTrackingController::class, 'previewQuantumTravelerRebind'])->name('vendor-tracking.quantum-lines.rebind-preview');
    Route::post('/vendor-tracking/quantum-ro-lines/{quantumRoLine}/rebind-traveler', [VendorTrackingController::class, 'rebindQuantumTraveler'])->name('vendor-tracking.quantum-lines.rebind');

    Route::get('/quality-assurance', [QualityAssuranceController::class, 'index'])->name('quality.index');
    Route::get('/quality-assurance/workorder', [QualityAssuranceController::class, 'workorder'])->name('quality.workorder');
    Route::get('/quality-assurance/serial-search', [QualityAssuranceController::class, 'serialSearch'])->name('quality.serial_search');
    Route::post('/quality-assurance/units', [QualityAssuranceController::class, 'storeUnit'])->name('quality.units.store');
    Route::patch('/quality-assurance/workorders/{workorder}/top-fields', [QualityAssuranceController::class, 'updateTopFields'])
        ->name('quality.workorder.top_fields.update');
    Route::patch('/quality-assurance/workorders/{workorder}/certificate-state', [QualityAssuranceController::class, 'updateCertificateState'])
        ->name('quality.forms.certificate.state.update');
    Route::get('/quality-assurance/workorders/{workorder}/shipment-release-form', [QualityAssuranceController::class, 'shipmentReleaseForm'])
        ->name('quality.forms.shipment_release');
    Route::patch('/quality-assurance/workorders/{workorder}/shipment-technician', [QualityAssuranceController::class, 'updateShipmentTechnician'])
        ->name('quality.forms.shipment_technician.update');
    Route::get('/quality-assurance/workorders/{workorder}/log-card-form', [QualityAssuranceController::class, 'logCardForm'])
        ->name('quality.forms.log_card');
    Route::post('/quality-assurance/workorders/{workorder}/log-card-form', [QualityAssuranceController::class, 'updateLogCardForm'])
        ->name('quality.forms.log_card.update');
    Route::get('/quality-assurance/workorders/{workorder}/certificate-form', [QualityAssuranceController::class, 'certificateForm'])
        ->name('quality.forms.certificate');
    Route::post('/quality-assurance/workorders/{workorder}/quality-documents', [QualityAssuranceController::class, 'storeQualityDocuments'])
        ->name('quality.documents.store');
    Route::delete('/quality-assurance/workorders/{workorder}/quality-documents/{media}', [QualityAssuranceController::class, 'destroyQualityDocument'])
        ->name('quality.documents.destroy');
    Route::get('/quality-assurance/workorders/{workorder}/quality-documents/{media}', [QualityAssuranceController::class, 'showQualityDocument'])
        ->name('quality.documents.show');
    Route::get('/quality-assurance/workorders/{workorder}/quality-documents/{media}/download', [QualityAssuranceController::class, 'downloadQualityDocument'])
        ->name('quality.documents.download');

    Route::post('/components/store_from_inspection', [ComponentController::class, 'storeFromInspection'])->name('components.storeFromInspection');

    Route::get('tdr-processes/processesForm/{id}', [TdrProcessController::class, 'processesForm'])->name('tdr-processes.processesForm');
    Route::get('tdr-processes/travelForm/{id}', [TdrProcessController::class, 'travelForm'])->name('tdr-processes.travelForm');
    Route::get('tdr-processes/attachments/{tdr}', [TdrProcessController::class, 'attachments'])->name('tdr-processes.attachments');
    Route::get('tdr-processes/travelerGroupStandardForm/{tdrId}', [TdrProcessController::class, 'travelerGroupStandardForm'])->name('tdr-processes.travelerGroupStandardForm');

    Route::get('/tdr/{tdrId}/create-processes', [TdrProcessController::class, 'createProcesses'])->name('tdr-processes.createProcesses');
    Route::get('/tdr/{tdrId}/processes', [TdrProcessController::class, 'processes'])->name('tdr-processes.processes');
    Route::get('/tdr/{tdrId}/processes-body', [TdrProcessController::class, 'processesBodyPartial'])->name('tdr-processes.processesBody');
    Route::delete('/tdr/{tdr}/processes/selected', [TdrProcessController::class, 'destroySelected'])->name('tdr-processes.destroy-selected');
    Route::get('tdr-processes/edit-form/{id}', [TdrProcessController::class, 'editFormPartial'])->name('tdr-processes.editForm');
    Route::post('/tdr/{tdrId}/combined-form', [TdrProcessController::class, 'combinedForm'])->name('tdr-processes.combinedForm');
    Route::get('/tdr/{tdrId}/package-forms', [TdrProcessController::class, 'packageForms'])->name('tdr-processes.packageForms');
    Route::get('/tdr/{tdrId}/traveler', [TdrProcessController::class, 'traveler'])->name('tdr-processes.traveler');
    Route::get('/get-process/{processNameId}', [TdrProcessController::class, 'getProcess'])->name('tdr-processes.get-process');
    Route::post('/tdr-processes/update-order', [TdrProcessController::class, 'updateOrder'])->name('tdr-processes.update-order');
    Route::post('/tdr/{tdrId}/traveler-group', [TdrProcessController::class, 'travelerGroup'])->name('tdr-processes.traveler-group');
    Route::get('/tdr/{tdrId}/traveler-rebind-suggestions', [TdrProcessController::class, 'travelerRebindSuggestions'])->name('tdr-processes.traveler-rebind-suggestions');
    Route::post('/tdr/{tdrId}/traveler-ungroup', [TdrProcessController::class, 'travelerUngroup'])->name('tdr-processes.traveler-ungroup');

    Route::get('wo_bushings/processesForm/{id}/{processNameId}', [WoBushingController::class, 'processesForm'])->name('wo_bushings.processesForm');

    Route::get('wo_bushings/specProcessForm/{id}', [WoBushingController::class, 'specProcessForm'])->name('wo_bushings.specProcessForm');

//    Route::get('api/get-components-by-manual', [TdrController::class, 'getComponentsByManual'])->name('api.get-components-by-manual');

    Route::get('/rm_reports/create/{id}', fn($id) => redirect()->route('rm_reports.show', $id))->name('rm_reports.create');
    Route::get('/rm_reports/partial/{workorder_id}', [RmReportController::class, 'partial'])->name('rm_reports.partial');
    Route::delete('/rm_reports/multiple', [RmReportController::class, 'destroyMultiple'])->name('rm_reports.destroy.multiple');
    Route::resource('/rm_reports', RmReportController::class)->except('create', 'edit');
    Route::get('/rm_reports/{id}/edit', fn($id) => redirect()->route('rm_reports.show', $id))->name('rm_reports.edit');
    Route::post('/rm_reports/save-to-workorder', [RmReportController::class, 'saveToWorkorder'])->name('rm_reports.save.to.workorder');
    Route::get('rm_reports/rmRecordForm/{id}',[RmReportController::class,'rmRecordForm'])->name('rm_reports.rmRecordForm');
    Route::get('/rm_reports/get-record/{id}', [RmReportController::class, 'getRecord'])->name('rm_reports.getRecord');
    Route::put('/rm_reports/update-record/{id}', [RmReportController::class, 'updateRecord'])->name('rm_reports.updateRecord');

    Route::get('/api/get-components-by-manual', [TdrController::class, 'getComponentsByManual'])->name('api.get-components-by-manual');

    Route::post('manuals/{manual}/csv', [ManualCsvController::class, 'store'])->name('manuals.csv.store');

    Route::get('manuals/{manual}/std-processes/components-for-add', [ManualStdProcessController::class, 'componentsForAdd'])->name('manuals.std-processes.components-for-add');
    Route::post('manuals/{manual}/std-processes', [ManualStdProcessController::class, 'store'])->name('manuals.std-processes.store');
    Route::put('manuals/{manual}/std-processes/{stdProcess}', [ManualStdProcessController::class, 'update'])->name('manuals.std-processes.update');
    Route::delete('manuals/{manual}/std-processes/{stdProcess}', [ManualStdProcessController::class, 'destroy'])->name('manuals.std-processes.destroy');
    Route::post('manuals/{manual}/service-bulletins', [ManualServiceBulletinController::class, 'store'])->name('manuals.service-bulletins.store');
    Route::patch('manuals/{manual}/service-bulletins/reorder', [ManualServiceBulletinController::class, 'reorder'])->name('manuals.service-bulletins.reorder');
    Route::put('manuals/{manual}/service-bulletins/{serviceBulletin}', [ManualServiceBulletinController::class, 'update'])->name('manuals.service-bulletins.update');
    Route::delete('manuals/{manual}/service-bulletins/{serviceBulletin}', [ManualServiceBulletinController::class, 'destroy'])->name('manuals.service-bulletins.destroy');
    Route::post('manuals/{manual}/revision-checks', [ManualController::class, 'storeRevisionCheck'])->name('manuals.revision-checks.store');

    // Notification

    Route::get('/notifications', [NotificationController::class, 'index'])->name('notifications.index');
    Route::get('/notifications/unread-count', [NotificationController::class, 'unreadCount'])->name('notifications.unreadCount');
    Route::get('/notifications/latest', [NotificationController::class, 'latest'])->name('notifications.latest');
    Route::post('/notifications/{id}/read', [NotificationController::class, 'markRead'])->name('notifications.read');
    Route::post('/notifications/read-all', [NotificationController::class, 'readAll'])->name('notifications.readAll');
    Route::delete('/notifications/{id}', [NotificationController::class, 'destroy'])->name('notifications.destroy');
    Route::get('/notifications/settings', [NotificationController::class, 'show'])->name('notifications.settings.show');
    Route::post('/notifications/settings', [NotificationController::class, 'save'])->name('notifications.settings.save');
    Route::delete('/notifications', [NotificationController::class, 'deleteAll'])->name('notifications.deleteAll');



    Route::get('/admin/activity', [ActivityLogController::class, 'index'])->name('admin.activity.index');
    Route::post('/admin/activity/purge', [ActivityLogController::class, 'purge'])->name('admin.activity.purge');
    Route::post('/admin/database-backup', [DatabaseBackupController::class, 'store'])->name('admin.database.backup');
    Route::post('/reports/table/pdf', [ReportController::class, 'tablePdf'])->name('reports.table.pdf');
    Route::patch('/workorders/{workorder}/storage', [WorkorderController::class, 'updateStorage'])->name('workorders.storage.update');

});

Route::middleware(['auth', 'verified', 'desktop'])->prefix('admin')->group(function () {
    Route::get('/project-settings/birthday-background/state', [ProjectSettingController::class, 'birthdayBackgroundState'])
        ->name('admin.project-settings.birthday-background.state');
    Route::get('/project-settings/birthday-background/image', [ProjectSettingController::class, 'birthdayBackgroundImage'])
        ->name('admin.project-settings.birthday-background.image');
    Route::get('/project-settings/internet-background/{user}', [ProjectSettingController::class, 'internetBackground'])
        ->name('admin.project-settings.internet-background.show');
    Route::post('/project-settings/internet-background/{user}', [ProjectSettingController::class, 'internetBackground'])
        ->middleware('throttle:10,1')->name('admin.project-settings.internet-background.refresh');
    Route::patch('/project-settings/internet-background/{user}', [ProjectSettingController::class, 'internetBackground'])
        ->middleware('throttle:10,1')->name('admin.project-settings.internet-background.update');
    Route::get('/project-settings/user-background/{user}', [ProjectSettingController::class, 'showUserBackground'])
        ->name('admin.project-settings.user-background.show');

    Route::middleware('systemAdmin')->group(function () {
        Route::get('/scan-reviews', [\App\Http\Controllers\Admin\ScanReviewController::class, 'index'])
            ->name('admin.scan-reviews.index');
        Route::get('/scan-reviews/status', [\App\Http\Controllers\Admin\ScanReviewController::class, 'status'])
            ->name('admin.scan-reviews.status');
        Route::get('/scan-reviews/{review}/pdf', [\App\Http\Controllers\Admin\ScanReviewController::class, 'show'])
            ->whereUuid('review')->name('admin.scan-reviews.show');
        Route::post('/scan-reviews/{review}/assign', [\App\Http\Controllers\Admin\ScanReviewController::class, 'assign'])
            ->whereUuid('review')->name('admin.scan-reviews.assign');
        Route::get('/access', [AccessController::class, 'index'])->name('admin.access.index');
        Route::post('/access', [AccessController::class, 'store'])->name('admin.access.store');
        Route::put('/access/ec/menu', [AccessController::class, 'updateEcMenu'])->name('admin.access.ec-menu.update');
        Route::put('/access/{feature}/roles', [AccessController::class, 'updateRoles'])->name('admin.access.roles.update');
        Route::delete('/access/training-flag/{feature}/{user}', [AccessController::class, 'destroyTrainingFlag'])->name('admin.access.training-flag.destroy');
        Route::delete('/access/{access}', [AccessController::class, 'destroy'])->name('admin.access.destroy');
        Route::get('/project-settings', [ProjectSettingController::class, 'index'])->name('admin.project-settings.index');
        Route::post('/project-settings', [ProjectSettingController::class, 'update'])->name('admin.project-settings.update');
        Route::post('/project-settings/birthday-background', [ProjectSettingController::class, 'saveBirthdayBackground'])
            ->name('admin.project-settings.birthday-background.store');
        Route::post('/project-settings/user-background', [ProjectSettingController::class, 'storeUserBackground'])->name('admin.project-settings.user-background.store');
        Route::post('/project-settings/internet-background', [ProjectSettingController::class, 'saveInternetBackground'])->name('admin.project-settings.internet-background.store');
        Route::delete('/project-settings/user-background/{user}', [ProjectSettingController::class, 'destroyUserBackground'])->name('admin.project-settings.user-background.destroy');
        Route::get('/std-process-audit', [StdProcessAuditController::class, 'index'])->name('admin.std-process-audit.index');
    });

    Route::get('/ai-agent/history', [AiAgentController::class, 'history'])->name('admin.ai.history');
    Route::post('/ai-agent/chat', [AiAgentController::class, 'chat'])->name('admin.ai.chat');
    Route::post('/ai-agent/reset', [AiAgentController::class, 'reset'])->name('admin.ai.reset');
    Route::post('/notification-rules/email-preview', [NotificationEventRuleController::class, 'previewEmail'])
        ->name('admin.notification-rules.email-preview');
    Route::resource('/notification-rules', NotificationEventRuleController::class)
        ->except(['show', 'create', 'edit'])
        ->names('admin.notification-rules');
    Route::resource('/date-notifications', DateNotificationController::class)
        ->except(['show', 'create', 'edit'])
        ->names('admin.date-notifications');
    Route::get('/tests', [\App\Http\Controllers\Admin\TestDashboardController::class, 'index'])->name('admin.tests.index');
    Route::post('/tests/{suite}/run', [\App\Http\Controllers\Admin\TestDashboardController::class, 'run'])->name('admin.tests.run');
});




Route::middleware(['auth', 'verified'])->prefix('messages/screen')->group(function () {
    Route::get('/', [\App\Http\Controllers\Admin\ScreenMessageController::class, 'index'])->name('messages.screen.index');
    Route::post('/{message}/dismiss', [\App\Http\Controllers\Admin\ScreenMessageController::class, 'dismiss'])->whereNumber('message')->name('messages.screen.dismiss');
});

Route::middleware(['auth', 'verified', 'desktop'])->prefix('admin/messages')->group(function () {

    Route::get('/users', [\App\Http\Controllers\Admin\MessageController::class, 'users'])->name('admin.messages.users');
    Route::post('/send', [\App\Http\Controllers\Admin\MessageController::class, 'send'])->name('admin.messages.send');
    Route::get('/groups', [\App\Http\Controllers\Admin\MessageGroupController::class, 'index'])->name('admin.messages.groups.index');
    Route::post('/groups', [\App\Http\Controllers\Admin\MessageGroupController::class, 'store'])->name('admin.messages.groups.store');
    Route::put('/groups/{messageGroup}', [\App\Http\Controllers\Admin\MessageGroupController::class, 'update'])->name('admin.messages.groups.update');
    Route::delete('/groups/{messageGroup}', [\App\Http\Controllers\Admin\MessageGroupController::class, 'destroy'])->name('admin.messages.groups.destroy');


});


Route::middleware(['auth', 'verified', 'desktop'])
    ->prefix('admin')
    ->group(function () {

        Route::patch('{directory}/toggle/{id}/{field}', [DirectoryController::class, 'toggle'])->name('directories.toggle');
        Route::get('process_names/sp-form-preview', [TdrPrintFormController::class, 'specProcessFormPreview'])->name('process_names.sp-form-preview');
        Route::get('process_names/{processName}/print-attachments', [\App\Http\Controllers\Admin\ProcessPrintAttachmentController::class, 'index'])->name('process-print-attachments.index');
        Route::post('process_names/{processName}/print-attachments', [\App\Http\Controllers\Admin\ProcessPrintAttachmentController::class, 'store'])->name('process-print-attachments.store');
        Route::patch('process_names/{processName}/print-attachments/{media}/manual', [\App\Http\Controllers\Admin\ProcessPrintAttachmentController::class, 'assignManual'])->name('process-print-attachments.assign-manual');
        Route::delete('process_names/{processName}/print-attachments/{media}', [\App\Http\Controllers\Admin\ProcessPrintAttachmentController::class, 'destroy'])->name('process-print-attachments.destroy');
        Route::get('process_names/{processName}/print-attachments/{media}/image', [\App\Http\Controllers\Admin\ProcessPrintAttachmentController::class, 'image'])->name('process-print-attachments.image');
        Route::patch('{directory}/{id}/field/{field}', [DirectoryController::class, 'updateField'])->name('directories.field.update');

        foreach (array_keys(config('directories')) as $slug) {
            $storeRouteName = $slug === 'vendors' ? 'directories.vendors.store' : "{$slug}.store";

            Route::resource($slug, DirectoryController::class)
                ->only(['index', 'store', 'update', 'destroy'])
                ->parameters([$slug => 'id']) // чтобы было {id}, а не {role}/{plane}
                ->names([
                    'index'   => "{$slug}.index",
                    'store'   => $storeRouteName,
                    'update'  => "{$slug}.update",
                    'destroy' => "{$slug}.destroy",
                ]);
        }
    });
