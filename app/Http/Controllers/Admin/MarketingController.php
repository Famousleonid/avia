<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Mail\MarketingWoEstimateDateMail;
use App\Models\Country;
use App\Models\Customer;
use App\Models\CustomerAircraft;
use App\Models\CustomerContact;
use App\Models\CustomerInteractionNote;
use App\Models\CustomerMarketingProfile;
use App\Models\Instruction;
use App\Models\MarketingCompanyType;
use App\Models\MarketingSegment;
use App\Models\MarketingWoEstimateNotification;
use App\Models\MarketingWoEstimateOpenReminder;
use App\Models\MarketingWoFile;
use App\Models\Manual;
use App\Models\Plane;
use App\Models\ProjectSetting;
use App\Models\Task;
use App\Models\Unit;
use App\Models\User;
use App\Models\UserUiSetting;
use App\Models\Workorder;
use App\Models\WorkStage;
use App\Services\MarketingWoEstimateNotificationService;
use App\Services\SalesNotificationFeed;
use App\Services\SalesReportService;
use App\Services\Workorders\WorkStageHistory;
use App\Services\Workorders\WorkStageService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class MarketingController extends Controller
{
    private const DATE_COMPARISONS = ['lt' => '<', 'gt' => '>', 'eq' => '='];
    private const WORKORDER_PAGE_SIZE = 50;
    private const WORKORDER_RELATIONS = [
        'customer:id,name', 'unit.manual.plane', 'unit.manual.planes', 'instruction', 'media', 'marketingFiles.reads',
    ];

    private const ESTIMATE_EMAIL_TEMPLATE_RULES = [
        'subject_template' => ['present', 'nullable', 'string', 'max:255', 'not_regex:/[\r\n]/'],
        'body_template' => ['present', 'nullable', 'string', 'max:10000'],
    ];

    private const ESTIMATE_EMAIL_DAYS_RULES = ['sometimes', 'required', 'integer', 'min:0', 'max:365'];
    private const ESTIMATE_EMAIL_EVENTS = ['estimate_date_entered', 'estimate_not_sent'];

    private const ADDRESS_CATEGORY_LABELS = [
        'logistics' => 'Logistics',
        'shipping' => 'Shipping',
        'marketing' => 'Marketing',
        'accounting' => 'Accounting',
        'purchasing' => 'Purchasing',
    ];

    private const CONTACT_TYPE_OPTIONS = [
        'WO Estimates',
        'WO Estimates/ Invoices',
        'Invoices',
        'Other',
    ];

    private const COMPANY_PROFILE_SEARCH_FIELDS = [
        'country', 'address', 'street_address', 'city', 'state_province', 'post_code', 'company_notes', 'terms_label',
    ];

    private const COMPANY_CONTACT_SEARCH_FIELDS = [
        'first_name', 'last_name', 'position', 'email', 'email_2', 'phone', 'cell_phone', 'contact_type',
    ];

    public function __construct(private WorkStageService $workStages) {}

    public function index(Request $request): View
    {
        $countries = Country::query()->where('active', true)->orderBy('sort_order')->orderBy('name')->get(['id', 'alpha2', 'name']);
        $users = User::query()
            ->withoutReviewAccounts()
            ->with(['role', 'featureAccesses'])
            ->orderBy('name')
            ->get(['id', 'name', 'selection_name_order', 'email', 'role_id']);
        $uiSettings = UserUiSetting::query()
            ->where('user_id', $request->user()->id)
            ->where('scope', 'marketing.index')
            ->pluck('value', 'key');
        $stageCatalog = $this->workStages->workflowStages();
        $initialWorkordersOnlyActive = $request->has('only_active')
            ? $request->boolean('only_active')
            : !$request->filled('wo') && $uiSettings->get('workorders_only_active') === true;
        $savedWorkorderFilters = $this->savedWorkorderFilters($uiSettings);
        $initialWorkorderCustomer = isset($savedWorkorderFilters['all']['wo_customer_id'])
            ? Customer::query()->find($savedWorkorderFilters['all']['wo_customer_id'], ['id', 'name'])
            : null;
        if (!$initialWorkorderCustomer) {
            unset($savedWorkorderFilters['all']['wo_customer_id']);
        }
        $initialAllWorkorderFilters = $savedWorkorderFilters['all'];
        foreach (array_keys($initialAllWorkorderFilters) as $key) {
            if (str_ends_with($key, '_op') && !isset($initialAllWorkorderFilters[substr($key, 0, -3)])) {
                unset($initialAllWorkorderFilters[$key]);
            }
        }
        if ($initialWorkordersOnlyActive) {
            $initialAllWorkorderFilters['only_active'] = 1;
        }

        return view('admin.marketing.index', [
            'salesNotificationCategories' => SalesNotificationFeed::CATEGORIES,
            'userUiSettingsInitial' => ['marketing.index' => (object) $uiSettings->all()],
            'initialWorkordersOnlyActive' => $initialWorkordersOnlyActive,
            'savedWorkorderFilters' => $savedWorkorderFilters,
            'initialWorkorderCustomer' => $initialWorkorderCustomer,
            'initialAllWorkorderFilters' => $initialAllWorkorderFilters,
            'initialAllWorkorders' => $this->workorderPage($initialAllWorkorderFilters, $stageCatalog),
            'companyTypes' => MarketingCompanyType::query()->orderBy('sort_order')->orderBy('name')->get(['id', 'name']),
            'segments' => MarketingSegment::query()->orderBy('sort_order')->orderBy('name')->get(['id', 'name']),
            'countries' => $countries,
            'companyCountryAliases' => $countries->mapWithKeys(fn (Country $country) => [$country->id => $this->countryFilterAliases($country)]),
            'planes' => Plane::query()->orderBy('type')->get(['id', 'type']),
            'workorderStageOptions' => $stageCatalog->pluck('name', 'workflow_key'),
            'workorderTaskOptions' => Instruction::query()->orderBy('name')->orderBy('id')->pluck('name', 'id'),
            'componentManuals' => Manual::query()
                ->whereHas('units')
                ->orderBy('title')
                ->orderBy('number')
                ->get(['id', 'number', 'title']),
            'users' => $users
                ->sortBy(fn (User $user) => mb_strtolower($user->selection_name))
                ->values(),
            'marketingFileRecipients' => $users
                ->filter(fn (User $user): bool => $user->email && Gate::forUser($user)->allows('feature.marketing'))
                ->sortBy(fn (User $user) => mb_strtolower($user->selection_name))
                ->values(),
            'lifecycleOptions' => $this->lifecycleOptions(),
            'addressCategoryLabels' => $this->addressCategoryLabels(),
            'woEstimateEmailRecipients' => implode("\n", ProjectSetting::marketingWoEstimateEmailRecipients()),
            'woEstimateEmailTemplates' => ProjectSetting::marketingWoEstimateEmailTemplates(),
            'woEstimateEmailVariables' => MarketingWoEstimateDateMail::VARIABLES,
            'woEstimateEmailDelivery' => ProjectSetting::marketingWoEstimateEmailDelivery(),
            'woEstimateOpenReminder' => ProjectSetting::marketingWoEstimateOpenReminderSettings(),
            'woEstimateOpenReminderVariables' => MarketingWoEstimateDateMail::OPEN_REMINDER_VARIABLES,
        ]);
    }

    public function updateWoEstimateEmailSettings(
        Request $request,
        MarketingWoEstimateNotificationService $estimateNotifications,
    ): JsonResponse {
        $openReminder = $request->input('event') === 'estimate_not_sent';
        $data = $request->validate([
            'event' => ['sometimes', Rule::in(self::ESTIMATE_EMAIL_EVENTS)],
            'marketing_wo_estimate_email_recipients' => ['present', 'nullable', 'string', 'max:4000'],
            ...self::ESTIMATE_EMAIL_TEMPLATE_RULES,
            'send_immediately' => ['sometimes', 'required', 'boolean'],
            'repeat_every_days' => $openReminder ? ['required', 'integer', 'min:1', 'max:365'] : self::ESTIMATE_EMAIL_DAYS_RULES,
            'repeat_enabled' => ['sometimes', 'required', 'boolean'],
        ]);

        $emails = array_values(array_unique(preg_split('/[\s,;]+/', strtolower(
            $data['marketing_wo_estimate_email_recipients'] ?? ''
        ), -1, PREG_SPLIT_NO_EMPTY)));
        foreach ($emails as $email) {
            if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                throw ValidationException::withMessages([
                    'marketing_wo_estimate_email_recipients' => "Invalid email: {$email}",
                ]);
            }
        }

        if ($openReminder) {
            $settings = ProjectSetting::query()->updateOrCreate(
                ['key' => ProjectSetting::MARKETING_WO_ESTIMATE_OPEN_REMINDER],
                ['value' => [
                    'emails' => $emails,
                    'days' => (int) $data['repeat_every_days'],
                    'subject_template' => $data['subject_template'],
                    'body_template' => ProjectSetting::expandMarketingWoEstimateEmailBody($data['body_template']),
                ]],
            );

            return response()->json([
                'marketing_wo_estimate_email_recipients' => implode("\n", $emails),
                'subject_template' => $settings->value['subject_template'],
                'body_template' => $settings->value['body_template'],
                'send_immediately' => false,
                'repeat_every_days' => $settings->value['days'],
                'repeat_enabled' => false,
            ]);
        }

        $delivery = ProjectSetting::marketingWoEstimateEmailDelivery();
        $repeatDays = (int) ($data['repeat_every_days'] ?? $delivery['repeat_every_days']);
        $repeatEnabled = $repeatDays > 0 && (bool) ($data['repeat_enabled'] ?? $delivery['repeat_enabled']);
        $settings = DB::transaction(function () use ($estimateNotifications, $delivery, $repeatDays, $repeatEnabled, $emails, $data): ProjectSetting {
            $settings = ProjectSetting::setMarketingWoEstimateEmailSettings(
                $emails,
                $data['subject_template'],
                $data['body_template'],
                (bool) ($data['send_immediately'] ?? $delivery['send_immediately']),
                $repeatDays,
                $repeatEnabled,
            );
            $oldInterval = $delivery['repeat_enabled'] ? $delivery['repeat_every_days'] : 0;
            $newInterval = $repeatEnabled ? $repeatDays : 0;
            if ($newInterval !== $oldInterval) {
                $estimateNotifications->rescheduleRepeats($newInterval);
            }

            return $settings;
        });

        return response()->json([
            'marketing_wo_estimate_email_recipients' => implode("\n", $emails),
            'subject_template' => $settings->value['subject_template'],
            'body_template' => $settings->value['body_template'],
            'send_immediately' => $settings->value['send_immediately'],
            'repeat_every_days' => $settings->value['repeat_every_days'],
            'repeat_enabled' => $settings->value['repeat_enabled'],
        ]);
    }

    public function previewWoEstimateEmail(Request $request): JsonResponse
    {
        $openReminder = $request->input('event') === 'estimate_not_sent';
        $templates = $request->validate([
            'event' => ['sometimes', Rule::in(self::ESTIMATE_EMAIL_EVENTS)],
            ...self::ESTIMATE_EMAIL_TEMPLATE_RULES,
            'repeat_every_days' => $openReminder ? ['required', 'integer', 'min:1', 'max:365'] : self::ESTIMATE_EMAIL_DAYS_RULES,
        ]);
        $days = isset($templates['repeat_every_days']) ? (int) $templates['repeat_every_days'] : null;
        $workorder = new Workorder([
            'number' => 100001,
            'wo_estimate_amount' => $openReminder ? null : '4200.00',
            'open_at' => today()->subDays($days ?? 10),
            'customer_po' => 'RO-100001',
            'description' => 'Main landing gear',
            'serial_number' => '00123',
            'wo_terms' => 'NET 30',
        ]);
        $workorder->setRelation('unit', new Unit(['part_number' => '2801A0000-04']));
        $workorder->setRelation('instruction', new Instruction(['name' => 'Overhaul']));
        $workorder->setRelation('customer', new Customer(['name' => 'Example Customer']));

        $notification = $openReminder ? new MarketingWoEstimateOpenReminder()
            : new MarketingWoEstimateNotification(['estimate_date' => now()->toDateString()]);
        $notification->setRelation('workorder', $workorder);

        $mail = (new MarketingWoEstimateDateMail(
            $notification,
            $templates,
            preview: true,
            repeatDays: $days,
        ))->build();

        return response()->json([
            'subject' => $mail->subject,
            'html' => view($mail->view, $mail->viewData)->render(),
        ]);
    }

    public function customers(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'company_type_id' => ['nullable', 'integer', 'exists:marketing_company_types,id'],
            'segment_id' => ['nullable', 'integer', 'exists:marketing_segments,id'],
            'plane_id' => ['nullable', 'integer', 'exists:planes,id'],
            'country_id' => ['nullable', 'integer', 'exists:countries,id'],
            'country' => ['nullable', 'string', 'max:120'],
            'lifecycle_status' => ['nullable', Rule::in(array_keys($this->lifecycleOptions()))],
            'follow_up' => ['nullable', Rule::in(['due', 'upcoming', 'none'])],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:75'],
            'directory' => ['nullable', 'boolean'],
        ]);

        $q = trim((string) ($filters['q'] ?? ''));
        $perPage = (int) ($filters['per_page'] ?? 40);
        $today = now()->toDateString();

        $query = Customer::query()
            ->with([
                'marketingProfile.companyType',
                'marketingProfile.segment',
                'marketingProfile.countryRef',
                'marketingAircraft.plane',
                'marketingContacts',
            ])
            ->withCount(['workorders', 'marketingContacts'])
            ->orderBy('name')
            ->orderBy('id');

        if (!empty($filters['directory'])) {
            return response()->json([
                'items' => $query->get()->map(fn (Customer $customer) => $this->companyTableRow($customer) + [
                    'directory_filter' => $this->companyDirectoryFilter($customer),
                ]),
            ]);
        }

        $query->withCount('marketingNotes');

        if ($q !== '') {
            $like = '%' . $this->escapeLike($q) . '%';

            $query->where(function ($inner) use ($like) {
                $inner->where('name', 'like', $like)
                    ->orWhereHas('marketingProfile', function ($profile) use ($like) {
                        $profile->whereRaw('CAST(address_categories AS CHAR) LIKE ?', [$like]);
                        foreach (self::COMPANY_PROFILE_SEARCH_FIELDS as $field) {
                            $profile->orWhere($field, 'like', $like);
                        }
                    })
                    ->orWhereHas('marketingProfile.countryRef', function ($country) use ($like) {
                        $country->where('name', 'like', $like)
                            ->orWhere('alpha2', 'like', $like);
                    })
                    ->orWhereHas('marketingContacts', function ($contact) use ($like) {
                        $contact->where(function ($terms) use ($like) {
                            foreach (self::COMPANY_CONTACT_SEARCH_FIELDS as $field) {
                                $terms->orWhere($field, 'like', $like);
                            }
                        });
                    })
                    ->orWhereHas('marketingAircraft.plane', function ($plane) use ($like) {
                        $plane->where('type', 'like', $like);
                    });
            });
        }

        if (!empty($filters['company_type_id'])) {
            $query->whereHas('marketingProfile', fn ($profile) => $profile->where('company_type_id', (int) $filters['company_type_id']));
        }

        if (!empty($filters['segment_id'])) {
            $query->whereHas('marketingProfile', fn ($profile) => $profile->where('segment_id', (int) $filters['segment_id']));
        }

        if (!empty($filters['plane_id'])) {
            $query->whereHas('marketingAircraft', fn ($aircraft) => $aircraft->where('plane_id', (int) $filters['plane_id']));
        }

        if (!empty($filters['country_id'])) {
            $selectedCountry = Country::query()->find((int) $filters['country_id']);
            $legacyCountryNames = $selectedCountry ? $this->countryFilterAliases($selectedCountry) : [];

            $query->whereHas('marketingProfile', function ($profile) use ($filters, $legacyCountryNames): void {
                $profile->where('country_id', (int) $filters['country_id']);

                if ($legacyCountryNames !== []) {
                    $profile->orWhere(function ($legacy) use ($legacyCountryNames): void {
                        foreach ($legacyCountryNames as $legacyName) {
                            $legacy->orWhereRaw('LOWER(TRIM(country)) = ?', [$legacyName]);
                        }
                    });
                }
            });
        }

        if (!empty($filters['country'])) {
            $country = '%' . $this->escapeLike(trim((string) $filters['country'])) . '%';
            $query->whereHas('marketingProfile', function ($profile) use ($country): void {
                $profile->where('country', 'like', $country)
                    ->orWhereHas('countryRef', fn ($countryQuery) => $countryQuery->where('name', 'like', $country));
            });
        }

        if (!empty($filters['lifecycle_status'])) {
            $status = (string) $filters['lifecycle_status'];
            $query->where(function ($inner) use ($status) {
                $inner->whereHas('marketingProfile', fn ($profile) => $profile->where('lifecycle_status', $status));

                if ($status === CustomerMarketingProfile::STATUS_EXISTING) {
                    $inner->orWhereDoesntHave('marketingProfile');
                }
            });
        }

        if (!empty($filters['follow_up'])) {
            $query->whereHas('marketingProfile', function ($profile) use ($filters, $today) {
                if ($filters['follow_up'] === 'due') {
                    $profile->whereNotNull('next_follow_up_at')->whereDate('next_follow_up_at', '<=', $today);
                } elseif ($filters['follow_up'] === 'upcoming') {
                    $profile->whereNotNull('next_follow_up_at')->whereDate('next_follow_up_at', '>', $today);
                } elseif ($filters['follow_up'] === 'none') {
                    $profile->whereNull('next_follow_up_at');
                }
            });
        }

        $customers = $query->paginate($perPage);

        return response()->json([
            'items' => $customers->getCollection()->map(fn (Customer $customer) => $this->customerRow($customer))->values(),
            'pagination' => [
                'current_page' => $customers->currentPage(),
                'next_page' => $customers->hasMorePages() ? $customers->currentPage() + 1 : null,
                'has_more' => $customers->hasMorePages(),
                'per_page' => $customers->perPage(),
                'total' => $customers->total(),
            ],
        ]);
    }

    public function cities(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'country_id' => ['nullable', 'integer', 'exists:countries,id'],
            'q' => ['nullable', 'string', 'max:120'],
        ]);

        $query = CustomerMarketingProfile::query()
            ->whereNotNull('city')
            ->whereRaw("TRIM(city) <> ''");

        if (!empty($filters['country_id'])) {
            $selectedCountry = Country::query()->find((int) $filters['country_id']);
            $legacyCountryNames = $selectedCountry ? $this->countryFilterAliases($selectedCountry) : [];

            $query->where(function ($inner) use ($filters, $legacyCountryNames): void {
                $inner->where('country_id', (int) $filters['country_id']);

                if ($legacyCountryNames !== []) {
                    $inner->orWhere(function ($legacy) use ($legacyCountryNames): void {
                        foreach ($legacyCountryNames as $legacyName) {
                            $legacy->orWhereRaw('LOWER(TRIM(country)) = ?', [$legacyName]);
                        }
                    });
                }
            });
        }

        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            $query->where('city', 'like', '%' . $this->escapeLike($q) . '%');
        }

        $cities = $query
            ->select('city')
            ->distinct()
            ->orderBy('city')
            ->limit(25)
            ->pluck('city')
            ->map(fn ($city): string => trim((string) $city))
            ->filter()
            ->unique()
            ->values()
            ->map(fn (string $city): array => [
                'id' => $city,
                'text' => $city,
            ]);

        return response()->json(['results' => $cities]);
    }

    public function storeCustomer(Request $request): JsonResponse
    {
        $data = $this->validateProfilePayload($request, true);

        $customer = DB::transaction(function () use ($data) {
            $customer = Customer::query()->create(['name' => $data['name']]);
            $this->saveProfile($customer, $data);
            $this->syncAircraft($customer, $data['aircraft_ids'] ?? []);

            return $customer;
        });

        $this->logMarketingActivity(
            'created',
            $customer->fresh(),
            'Marketing company created',
            [],
            $this->customerAuditSnapshot($customer->fresh())
        );

        return response()->json([
            'ok' => true,
            'customer' => $this->customerDetail($customer->fresh()),
        ], 201);
    }

    public function showCustomer(Customer $customer): JsonResponse
    {
        return response()->json([
            'customer' => $this->customerDetail($customer),
        ]);
    }

    public function updateProfile(Request $request, Customer $customer): JsonResponse
    {
        $data = $this->validateProfilePayload($request, false);
        $old = $this->customerAuditSnapshot($customer->fresh());

        DB::transaction(function () use ($customer, $data) {
            if (array_key_exists('name', $data)) {
                $customer->update(['name' => $data['name']]);
            }

            $this->saveProfile($customer, $data);

            if (array_key_exists('aircraft_ids', $data)) {
                $this->syncAircraft($customer, $data['aircraft_ids'] ?? []);
            }
        });

        $fresh = $customer->fresh();
        $new = $this->customerAuditSnapshot($fresh);
        $this->logMarketingActivity(
            'updated',
            $fresh,
            'Marketing company updated',
            $old,
            $new
        );

        return response()->json([
            'ok' => true,
            'customer' => $this->customerDetail($fresh),
        ]);
    }

    public function storeContact(Request $request, Customer $customer): JsonResponse
    {
        $data = $this->validateContactPayload($request);
        $data['customer_id'] = $customer->id;

        if (! $customer->marketingContacts()->exists()) {
            $data['is_primary'] = true;
        }

        $contact = DB::transaction(function () use ($customer, $data) {
            $contact = CustomerContact::query()->create($data);
            $this->syncPrimaryContact($customer, $contact);

            return $contact;
        });

        $this->logMarketingActivity(
            'created',
            $contact->fresh(['customer']),
            'Marketing contact created',
            [],
            $this->contactAuditSnapshot($contact->fresh(['customer']))
        );

        return response()->json([
            'ok' => true,
            'contact' => $this->contactRow($contact->fresh()),
            'customer' => $this->customerDetail($customer->fresh()),
        ], 201);
    }

    public function updateContact(Request $request, CustomerContact $contact): JsonResponse
    {
        $data = $this->validateContactPayload($request);
        $old = $this->contactAuditSnapshot($contact->fresh(['customer']));

        DB::transaction(function () use ($contact, $data) {
            $contact->update($data);
            $this->syncPrimaryContact($contact->customer, $contact);
        });

        $fresh = $contact->fresh(['customer']);
        $this->logMarketingActivity(
            'updated',
            $fresh,
            'Marketing contact updated',
            $old,
            $this->contactAuditSnapshot($fresh)
        );

        return response()->json([
            'ok' => true,
            'contact' => $this->contactRow($fresh),
            'customer' => $this->customerDetail($contact->customer->fresh()),
        ]);
    }

    public function destroyContact(CustomerContact $contact): JsonResponse
    {
        $customer = $contact->customer;
        $old = $this->contactAuditSnapshot($contact->fresh(['customer']));

        DB::transaction(function () use ($customer, $contact) {
            $wasPrimary = (bool) $contact->is_primary;
            $contact->delete();

            if ($wasPrimary) {
                $next = $customer->marketingContacts()->first();
                if ($next) {
                    $next->update(['is_primary' => true]);
                }
            }
        });

        $this->logMarketingActivity(
            'deleted',
            $customer->fresh(),
            'Marketing contact deleted',
            $old,
            []
        );

        return response()->json([
            'ok' => true,
            'customer' => $this->customerDetail($customer->fresh()),
        ]);
    }

    public function storeNote(Request $request, Customer $customer): JsonResponse
    {
        $data = $this->validateNotePayload($request, true);
        $this->assertContactBelongsToCustomer($data['contact_id'] ?? null, $customer);

        $data['customer_id'] = $customer->id;
        $data['user_id'] = $request->user()?->id;

        $note = DB::transaction(function () use ($customer, $data) {
            $note = CustomerInteractionNote::query()->create($data);
            $this->syncProfileDates($customer);

            return $note;
        });

        $this->logMarketingActivity(
            'created',
            $note->fresh(['customer', 'contact', 'user']),
            'Marketing note created',
            [],
            $this->noteAuditSnapshot($note->fresh(['customer', 'contact', 'user']))
        );

        return response()->json([
            'ok' => true,
            'note' => $this->noteRow($note->fresh(['contact', 'user'])),
            'customer' => $this->customerDetail($customer->fresh()),
        ], 201);
    }

    public function updateNote(Request $request, CustomerInteractionNote $note): JsonResponse
    {
        $data = $this->validateNotePayload($request, false);
        $customer = $note->customer;
        $this->assertContactBelongsToCustomer($data['contact_id'] ?? null, $customer);
        $old = $this->noteAuditSnapshot($note->fresh(['customer', 'contact', 'user']));

        DB::transaction(function () use ($customer, $note, $data) {
            $note->update($data);
            $this->syncProfileDates($customer);
        });

        $fresh = $note->fresh(['customer', 'contact', 'user']);
        $this->logMarketingActivity(
            'updated',
            $fresh,
            'Marketing note updated',
            $old,
            $this->noteAuditSnapshot($fresh)
        );

        return response()->json([
            'ok' => true,
            'note' => $this->noteRow($fresh),
            'customer' => $this->customerDetail($customer->fresh()),
        ]);
    }

    public function destroyNote(CustomerInteractionNote $note): JsonResponse
    {
        $customer = $note->customer;
        $old = $this->noteAuditSnapshot($note->fresh(['customer', 'contact', 'user']));

        DB::transaction(function () use ($customer, $note) {
            $note->delete();
            $this->syncProfileDates($customer);
        });

        $this->logMarketingActivity(
            'deleted',
            $customer->fresh(),
            'Marketing note deleted',
            $old,
            []
        );

        return response()->json([
            'ok' => true,
            'customer' => $this->customerDetail($customer->fresh()),
        ]);
    }

    public function customerWorkorders(Request $request, Customer $customer): JsonResponse
    {
        return $this->listWorkorders($request, $customer);
    }

    public function allWorkorders(Request $request): JsonResponse
    {
        return $this->listWorkorders($request);
    }

    private function listWorkorders(Request $request, ?Customer $customer = null): JsonResponse
    {
        $data = $request->validate([
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:'.self::WORKORDER_PAGE_SIZE],
            'only_active' => ['nullable', 'boolean'],
            ...$this->workorderFilterRules(),
        ]);

        if ($customer) {
            $this->ensureProfile($customer);
        }

        return response()->json($this->workorderPage($data, $this->workStages->workflowStages(), $customer));
    }

    private function workorderFilterRules(): array
    {
        $dateComparison = ['nullable', Rule::in(array_keys(self::DATE_COMPARISONS))];

        return [
            'wo_customer_id' => ['nullable', 'integer', 'min:1'],
            'wo_q' => ['nullable', 'string', 'max:120'],
            'wo_number' => ['nullable', 'string', 'max:60'],
            'wo_status' => ['nullable', 'string', 'max:250'],
            'wo_stages' => ['nullable', 'string', 'max:1000'],
            'wo_ro' => ['nullable', 'string', 'max:120'],
            'wo_part' => ['nullable', 'string', 'max:120'],
            'wo_description' => ['nullable', 'string', 'max:120'],
            'wo_serial' => ['nullable', 'string', 'max:120'],
            'wo_task' => ['nullable', 'string', 'max:120'],
            'wo_task_ids' => ['nullable', 'string', 'max:1000', 'regex:/\A[1-9]\d*(?:,[1-9]\d*)*\z/'],
            'wo_terms' => ['nullable', 'string', 'max:120'],
            'wo_estimate' => ['nullable', 'string', 'max:120'],
            'wo_received_date' => ['nullable', 'string', 'max:60'],
            'wo_received_date_op' => $dateComparison,
            'wo_ecd' => ['nullable', 'string', 'max:60'],
            'wo_ecd_op' => $dateComparison,
            'wo_estimate_date' => ['nullable', 'string', 'max:60'],
            'wo_estimate_date_op' => $dateComparison,
            'wo_approval_date' => ['nullable', 'string', 'max:60'],
            'wo_approval_date_op' => $dateComparison,
            'wo_invoice' => ['nullable', 'string', 'max:60'],
            'wo_invoice_date' => ['nullable', 'string', 'max:60'],
            'wo_invoice_date_op' => $dateComparison,
            'wo_invoice_paid' => ['nullable', 'string', 'max:60'],
            'wo_invoice_paid_op' => $dateComparison,
            'wo_ship_date' => ['nullable', 'string', 'max:60'],
            'wo_ship_date_op' => $dateComparison,
            'wo_awb' => ['nullable', 'string', 'max:120'],
        ];
    }

    private function savedWorkorderFilters(Collection $uiSettings): array
    {
        $rules = Arr::except($this->workorderFilterRules(), ['wo_status', 'wo_task']);
        $viewRules = [
            'all' => Arr::except($rules, ['wo_ship_date', 'wo_ship_date_op', 'wo_awb']),
            'customer' => Arr::except($rules, ['wo_customer_id', 'wo_received_date', 'wo_received_date_op', 'wo_ecd', 'wo_ecd_op']),
        ];
        $filters = [];
        foreach ($viewRules as $view => $rules) {
            $saved = array_intersect_key((array) $uiSettings->get('workorders_filters_'.$view), $rules);
            $invalid = Validator::make($saved, $rules)->errors()->toArray();
            $filters[$view] = array_filter(
                array_diff_key($saved, $invalid),
                fn ($value) => $value !== null && $value !== '',
            );
        }

        return $filters;
    }

    private function workorderPage(array $data, Collection $stageCatalog, ?Customer $customer = null): array
    {
        $perPage = (int) ($data['per_page'] ?? self::WORKORDER_PAGE_SIZE);
        $companyFilter = $customer?->id ?? $data['wo_customer_id'] ?? null;
        $query = Workorder::query()
            ->when($companyFilter, fn ($query) => $query->where('customer_id', $companyFilter))
            ->when($data['only_active'] ?? false, fn ($query) => $query->notCompleted());
        $this->applyMarketingWorkorderColumnFilters($query, $data);

        $statusSearch = trim((string) ($data['wo_status'] ?? ''));
        $stageSelection = trim((string) ($data['wo_stages'] ?? ''));
        $globalSearch = trim((string) ($data['wo_q'] ?? ''));
        $statusKeys = $this->matchingStageKeys($stageCatalog, $statusSearch);
        if ($stageSelection !== '') {
            $selectedKeys = $stageCatalog->keys()->intersect(explode(',', $stageSelection));
            $statusKeys = $statusSearch === '' ? $selectedKeys : $statusKeys->intersect($selectedKeys);
        }
        $globalKeys = $this->matchingStageKeys($stageCatalog, $globalSearch);
        $stageKeysById = null;

        if ($statusKeys->isNotEmpty() || $globalKeys->isNotEmpty()) {
            $candidates = (clone $query)->get(['workorders.id', 'workorders.approve_at']);
            $stageKeysById = $this->workStages->keysForWorkorders($candidates);
        }

        if ($statusSearch !== '' || $stageSelection !== '') {
            $query->whereIntegerInRaw('workorders.id', $this->workorderIdsForStages($stageKeysById, $statusKeys));
        }

        if ($globalSearch !== '') {
            $this->applyMarketingWorkorderGlobalSearch(
                $query, $globalSearch, $this->workorderIdsForStages($stageKeysById, $globalKeys), $customer === null
            );
        }

        $workorders = $query
            ->with(self::WORKORDER_RELATIONS)
            ->orderByDesc('open_at')
            ->orderByDesc('number')
            ->orderByDesc('id')
            ->paginate($perPage, page: (int) ($data['page'] ?? 1));
        $stages = $this->workStages->stagesForWorkorders($workorders->getCollection());

        return [
            'items' => $workorders->getCollection()
                ->map(fn (Workorder $workorder) => $this->workorderRow(
                    $workorder,
                    $stageCatalog->get($stages->get($workorder->id)['key'] ?? ''),
                    $stages->get($workorder->id)['date'] ?? null
                ))
                ->values(),
            'pagination' => [
                'current_page' => $workorders->currentPage(),
                'next_page' => $workorders->hasMorePages() ? $workorders->currentPage() + 1 : null,
                'has_more' => $workorders->hasMorePages(),
                'per_page' => $workorders->perPage(),
                'total' => $workorders->total(),
            ],
        ];
    }

    public function updateWorkorderSalesFields(
        Request $request,
        Workorder $workorder,
        MarketingWoEstimateNotificationService $estimateNotifications
    ): JsonResponse
    {
        abort_if($workorder->is_draft, 404);

        $data = $request->validate([
            'wo_terms' => ['nullable', 'string', 'max:120'],
            'wo_estimate_amount' => ['nullable', 'string', 'max:60'],
            'estimate_date' => ['nullable', 'string', 'max:32'],
            'wo_estimate_sent_at' => ['sometimes', 'nullable', 'string', 'max:32'],
            'approve_date' => ['sometimes', 'nullable', 'date_format:Y-m-d,d/M/Y'],
            'sales_invoice_amount' => ['nullable', 'string', 'max:60'],
            'sales_invoice_date' => ['nullable', 'string', 'max:32'],
            'sales_invoice_paid_at' => ['sometimes', 'nullable', 'date_format:Y-m-d,d/M/Y'],
            'shipping_shipment_at' => ['nullable', 'string', 'max:32'],
            'shipping_awb_no' => ['nullable', 'string', 'max:255'],
        ]);

        $updates = [
            'wo_terms' => trim((string) ($data['wo_terms'] ?? '')) ?: null,
            'wo_estimate_amount' => $this->parseMoneyInput($data['wo_estimate_amount'] ?? null, 'wo_estimate_amount'),
            'sales_invoice_amount' => $this->parseMoneyInput($data['sales_invoice_amount'] ?? null, 'sales_invoice_amount'),
            'sales_invoice_date' => $this->parseDateInput($data['sales_invoice_date'] ?? null, 'sales_invoice_date'),
            'shipping_shipment_at' => $this->parseDateInput($data['shipping_shipment_at'] ?? null, 'shipping_shipment_at'),
            'shipping_awb_no' => trim((string) ($data['shipping_awb_no'] ?? '')) ?: null,
        ];

        if (array_key_exists('estimate_date', $data)) {
            $updates['wo_estimate_date'] = $this->parseDateInput($data['estimate_date'] ?? null, 'estimate_date');
        }

        if (array_key_exists('sales_invoice_paid_at', $data)) {
            $updates['sales_invoice_paid_at'] = parse_project_date($data['sales_invoice_paid_at']);
        }

        if (array_key_exists('wo_estimate_sent_at', $data)) {
            $sentDate = $this->parseDateInput($data['wo_estimate_sent_at'], 'wo_estimate_sent_at');
            if ($sentDate !== null && $sentDate > today()->toDateString()) {
                throw ValidationException::withMessages(['wo_estimate_sent_at' => 'The estimate sent date cannot be in the future.']);
            }
            $updates['wo_estimate_sent_at'] = $sentDate;
        }

        [$workorder, $estimateNotification] = DB::transaction(function () use ($workorder, $updates, $data, $request, $estimateNotifications): array {
            $workorder = Workorder::whereKey($workorder->id)->whereHas('customer')->lockForUpdate()->firstOrFail();
            $oldEstimateDate = $workorder->wo_estimate_date?->toDateString();
            if (array_key_exists('sales_invoice_paid_at', $updates)
                && $updates['sales_invoice_paid_at'] !== $workorder->sales_invoice_paid_at?->toDateString()) {
                $updates['invoice_paid_changed_by'] = $request->user()->name;
                $updates['invoice_paid_changed_at'] = now();
            }
            $workorder->forceFill($updates)->save();

            if (array_key_exists('approve_date', $data)) {
                $this->applyWorkorderApproval($workorder, parse_project_date($data['approve_date']), $request->user());
            }

            return [
                $workorder,
                $estimateNotifications->handleEstimateDateChange($workorder, $oldEstimateDate, $workorder->wo_estimate_date?->toDateString()),
            ];
        });

        if ($estimateNotification) {
            DB::afterCommit(fn () => $estimateNotifications->sendNotification($estimateNotification->id));
        }

        $this->ensureProfile($workorder->customer()->firstOrFail());

        return $this->workorderUpdateResponse($workorder);
    }

    public function updateWorkorderApproval(Request $request, Workorder $workorder): JsonResponse
    {
        $data = $request->validate([
            'approve_date' => ['present', 'nullable', 'date_format:Y-m-d,d/M/Y'],
        ]);
        $date = parse_project_date($data['approve_date']);

        $actor = $request->user();
        $workorder = DB::transaction(function () use ($workorder, $date, $actor): Workorder {
            $workorder = Workorder::whereKey($workorder->id)->whereHas('customer')->lockForUpdate()->firstOrFail();
            $this->applyWorkorderApproval($workorder, $date, $actor);

            return $workorder;
        });

        return $this->workorderUpdateResponse($workorder);
    }

    public function workorderStageHistory(Workorder $workorder, WorkStageHistory $history): JsonResponse
    {
        abort_if($workorder->is_draft, 404);

        return response()->json(['items' => $history->forWorkorder($workorder)]);
    }

    private function applyWorkorderApproval(Workorder $workorder, ?string $date, User $actor): void
    {
        if ($workorder->approve_at?->toDateString() === $date) {
            return;
        }

        $workorder->forceFill([
            'approve_at' => $date,
            'approve_name' => $date === null ? null : $actor->name,
            'approval_changed_by' => $actor->name,
            'approval_changed_at' => now(),
        ])->save();

        $task = Task::active()->where('name', 'Approved')->orderBy('id')->first();
        if (! $task) {
            return;
        }

        $main = $workorder->main()->firstOrNew(
            ['task_id' => $task->id],
            ['general_task_id' => $task->general_task_id],
        );
        if ($main->exists || $date !== null) {
            $main->user_id = $actor->id;
            $main->date_finish = $date;
            $workorder->main()->save($main);
        }
    }

    private function workorderUpdateResponse(Workorder $workorder): JsonResponse
    {
        $workorder->load(self::WORKORDER_RELATIONS);
        $milestone = $this->workStages->stagesForWorkorders(collect([$workorder]))->get($workorder->id);
        $stage = $milestone === null ? null : $this->workStages->workflowStages()->get($milestone['key']);

        return response()->json([
            'ok' => true,
            'workorder' => $this->workorderRow($workorder, $stage, $milestone['date'] ?? null),
        ]);
    }

    public function customerSalesReport(Request $request, Customer $customer, SalesReportService $reports): JsonResponse
    {
        $data = $request->validate([
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date', 'after_or_equal:date_from'],
        ]);

        $report = $reports->build([
            'report_type' => 'customer',
            'customer_id' => $customer->id,
            'date_from' => $data['date_from'] ?? now()->startOfYear()->format('Y-m-d'),
            'date_to' => $data['date_to'] ?? now()->endOfYear()->format('Y-m-d'),
        ]);

        return response()->json($report);
    }

    public function aircraftSalesReport(Request $request, SalesReportService $reports): JsonResponse
    {
        $data = $request->validate([
            'plane_id' => ['required', 'integer', 'exists:planes,id'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date', 'after_or_equal:date_from'],
        ]);

        $report = $reports->build([
            'report_type' => 'aircraft',
            'plane_id' => (int) $data['plane_id'],
            'date_from' => $data['date_from'] ?? now()->startOfYear()->format('Y-m-d'),
            'date_to' => $data['date_to'] ?? now()->endOfYear()->format('Y-m-d'),
        ]);

        return response()->json($report);
    }

    public function componentSalesReport(Request $request, SalesReportService $reports): JsonResponse
    {
        $data = $request->validate([
            'manual_id' => ['required', 'integer', 'exists:manuals,id'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date', 'after_or_equal:date_from'],
        ]);

        $report = $reports->build([
            'report_type' => 'component',
            'manual_id' => (int) $data['manual_id'],
            'date_from' => $data['date_from'] ?? now()->startOfYear()->format('Y-m-d'),
            'date_to' => $data['date_to'] ?? now()->endOfYear()->format('Y-m-d'),
        ]);

        return response()->json($report);
    }

    private function validateProfilePayload(Request $request, bool $creating): array
    {
        $rules = [
            'name' => [$creating ? 'required' : 'sometimes', 'string', 'max:250'],
            'lifecycle_status' => ['nullable', Rule::in(array_keys($this->lifecycleOptions()))],
            'country_id' => ['nullable', 'integer', 'exists:countries,id'],
            'country' => ['nullable', 'string', 'max:120'],
            'address' => ['nullable', 'string', 'max:2000'],
            'street_address' => ['nullable', 'string', 'max:2000'],
            'city' => ['nullable', 'string', 'max:120'],
            'state_province' => ['nullable', 'string', 'max:120'],
            'post_code' => ['nullable', 'string', 'max:40'],
            'company_notes' => ['nullable', 'string', 'max:8000'],
            'address_categories' => ['nullable', 'array'],
            'address_categories.*.key' => ['required_with:address_categories', Rule::in(array_keys(self::ADDRESS_CATEGORY_LABELS))],
            'address_categories.*.country_id' => ['nullable', 'integer', 'exists:countries,id'],
            'address_categories.*.city' => ['nullable', 'string', 'max:120'],
            'address_categories.*.state_province' => ['nullable', 'string', 'max:120'],
            'address_categories.*.post_code' => ['nullable', 'string', 'max:40'],
            'address_categories.*.street_address' => ['nullable', 'string', 'max:2000'],
            'company_type_id' => ['nullable', 'integer', 'exists:marketing_company_types,id'],
            'segment_id' => ['nullable', 'integer', 'exists:marketing_segments,id'],
            'terms_label' => ['nullable', 'string', 'max:120'],
            'owner_user_id' => ['nullable', 'integer', 'exists:users,id'],
            'aircraft_ids' => ['nullable', 'array'],
            'aircraft_ids.*' => ['integer', 'exists:planes,id'],
        ];

        return $request->validate($rules);
    }

    private function validateContactPayload(Request $request): array
    {
        return $request->validate([
            'first_name' => ['nullable', 'string', 'max:120'],
            'last_name' => ['nullable', 'string', 'max:120'],
            'position' => ['nullable', 'string', 'max:160'],
            'email' => ['nullable', 'email', 'max:190'],
            'email_2' => ['nullable', 'email', 'max:190'],
            'phone' => ['nullable', 'string', 'max:80'],
            'cell_phone' => ['nullable', 'string', 'max:80'],
            'contact_type' => ['nullable', Rule::in(self::CONTACT_TYPE_OPTIONS)],
            'is_primary' => ['nullable', 'boolean'],
            'is_active' => ['nullable', 'boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:65535'],
        ]);
    }

    private function validateNotePayload(Request $request, bool $creating): array
    {
        $data = $request->validate([
            'contact_id' => ['nullable', 'integer', 'exists:customer_contacts,id'],
            'subject' => ['nullable', 'string', 'max:255'],
            'note' => [$creating ? 'required' : 'sometimes', 'string', 'max:8000'],
            'interaction_at' => ['nullable', 'string', 'max:40'],
            'follow_up_at' => ['nullable', 'string', 'max:40'],
            'follow_up_status' => ['nullable', Rule::in([
                CustomerInteractionNote::STATUS_OPEN,
                CustomerInteractionNote::STATUS_DONE,
                CustomerInteractionNote::STATUS_CANCELLED,
            ])],
        ]);

        if (array_key_exists('subject', $data)) {
            $data['subject'] = $this->nullableString($data['subject']);
        }

        if (! array_key_exists('interaction_at', $data) || blank($data['interaction_at'])) {
            if ($creating) {
                $data['interaction_at'] = now()->toDateString();
            } else {
                unset($data['interaction_at']);
            }
        } else {
            $data['interaction_at'] = $this->parseDateInput($data['interaction_at'], 'interaction_at');
        }

        if (array_key_exists('follow_up_at', $data)) {
            $data['follow_up_at'] = $this->parseDateInput($data['follow_up_at'], 'follow_up_at');
        }

        if (! array_key_exists('follow_up_status', $data) && $creating) {
            $data['follow_up_status'] = CustomerInteractionNote::STATUS_OPEN;
        }

        return $data;
    }

    private function saveProfile(Customer $customer, array $data): CustomerMarketingProfile
    {
        $profile = $this->ensureProfile($customer);
        $countryId = $profile->country_id;
        $countryName = $profile->country;

        if (array_key_exists('country_id', $data)) {
            $countryId = $data['country_id'] ? (int) $data['country_id'] : null;
            $countryName = $countryId
                ? Country::query()->whereKey($countryId)->value('name')
                : null;
        } elseif (array_key_exists('country', $data)) {
            $countryName = $this->nullableString($data['country'] ?? null);
        }

        $streetAddress = $profile->street_address ?? $profile->address;
        if (array_key_exists('street_address', $data)) {
            $streetAddress = $this->nullableString($data['street_address']);
        } elseif (array_key_exists('address', $data)) {
            $streetAddress = $this->nullableString($data['address']);
        }

        $city = array_key_exists('city', $data) ? $this->nullableString($data['city']) : $profile->city;
        $stateProvince = array_key_exists('state_province', $data) ? $this->nullableString($data['state_province']) : $profile->state_province;
        $postCode = array_key_exists('post_code', $data) ? $this->nullableString($data['post_code']) : $profile->post_code;
        $addressCategories = array_key_exists('address_categories', $data)
            ? $this->normalizeAddressCategoriesForStorage($data['address_categories'], $profile, [
                'country_id' => $countryId,
                'city' => $city,
                'state_province' => $stateProvince,
                'post_code' => $postCode,
                'street_address' => $streetAddress,
            ])
            : $profile->address_categories;

        $profile->fill([
            'lifecycle_status' => array_key_exists('lifecycle_status', $data) ? ($data['lifecycle_status'] ?? CustomerMarketingProfile::STATUS_EXISTING) : ($profile->lifecycle_status ?? CustomerMarketingProfile::STATUS_EXISTING),
            'country_id' => $countryId,
            'country' => $countryName,
            'address' => $streetAddress,
            'street_address' => $streetAddress,
            'city' => $city,
            'state_province' => $stateProvince,
            'post_code' => $postCode,
            'company_notes' => array_key_exists('company_notes', $data) ? $this->nullableString($data['company_notes']) : $profile->company_notes,
            'address_categories' => $addressCategories,
            'company_type_id' => array_key_exists('company_type_id', $data) ? $data['company_type_id'] : $profile->company_type_id,
            'segment_id' => array_key_exists('segment_id', $data) ? $data['segment_id'] : $profile->segment_id,
            'terms_label' => array_key_exists('terms_label', $data) ? $this->nullableString($data['terms_label']) : $profile->terms_label,
            'owner_user_id' => array_key_exists('owner_user_id', $data) ? $data['owner_user_id'] : $profile->owner_user_id,
        ]);

        $profile->save();

        return $profile;
    }

    private function syncAircraft(Customer $customer, array $planeIds): void
    {
        $ids = collect($planeIds)
            ->map(fn ($id) => (int) $id)
            ->filter()
            ->unique()
            ->values();

        CustomerAircraft::query()
            ->where('customer_id', $customer->id)
            ->when($ids->isNotEmpty(), fn ($query) => $query->whereNotIn('plane_id', $ids->all()))
            ->delete();

        if ($ids->isEmpty()) {
            CustomerAircraft::query()->where('customer_id', $customer->id)->delete();
            return;
        }

        foreach ($ids as $planeId) {
            CustomerAircraft::query()->firstOrCreate([
                'customer_id' => $customer->id,
                'plane_id' => $planeId,
            ]);
        }
    }

    private function syncPrimaryContact(Customer $customer, CustomerContact $contact): void
    {
        if (! $contact->is_primary) {
            return;
        }

        CustomerContact::query()
            ->where('customer_id', $customer->id)
            ->where('id', '!=', $contact->id)
            ->update(['is_primary' => false]);
    }

    private function assertContactBelongsToCustomer(mixed $contactId, Customer $customer): void
    {
        if (! $contactId) {
            return;
        }

        $belongs = CustomerContact::query()
            ->whereKey((int) $contactId)
            ->where('customer_id', $customer->id)
            ->exists();

        if (! $belongs) {
            throw ValidationException::withMessages(['contact_id' => 'Contact does not belong to this customer.']);
        }
    }

    private function syncProfileDates(Customer $customer): void
    {
        $profile = $this->ensureProfile($customer);

        $profile->last_contact_at = CustomerInteractionNote::query()
            ->where('customer_id', $customer->id)
            ->max('interaction_at');

        $profile->next_follow_up_at = CustomerInteractionNote::query()
            ->where('customer_id', $customer->id)
            ->where('follow_up_status', CustomerInteractionNote::STATUS_OPEN)
            ->whereNotNull('follow_up_at')
            ->min('follow_up_at');

        $profile->save();
    }

    private function ensureProfile(Customer $customer): CustomerMarketingProfile
    {
        return CustomerMarketingProfile::query()->firstOrCreate(
            ['customer_id' => $customer->id],
            ['lifecycle_status' => CustomerMarketingProfile::STATUS_EXISTING]
        );
    }

    private function customerDetail(Customer $customer): array
    {
        $this->ensureProfile($customer);

        $customer->load([
            'marketingProfile.companyType',
            'marketingProfile.segment',
            'marketingProfile.owner',
            'marketingProfile.countryRef',
            'marketingAircraft.plane',
            'marketingContacts',
            'marketingNotes.contact',
            'marketingNotes.user',
        ]);
        $customer->loadCount(['workorders', 'marketingContacts', 'marketingNotes']);

        return array_merge($this->customerRow($customer), [
            'profile' => $this->profileRow($customer->marketingProfile),
            'contacts' => $customer->marketingContacts->map(fn (CustomerContact $contact) => $this->contactRow($contact))->values(),
            'notes' => $customer->marketingNotes->take(30)->map(fn (CustomerInteractionNote $note) => $this->noteRow($note))->values(),
            'directory_filter' => $this->companyDirectoryFilter($customer),
        ]);
    }

    private function customerRow(Customer $customer): array
    {
        $profile = $customer->marketingProfile;
        $streetAddress = (string) ($profile?->street_address ?? $profile?->address ?? '');

        return $this->companyTableRow($customer) + [
            'address' => $streetAddress,
            'street_address' => $streetAddress,
            'city' => (string) ($profile?->city ?? ''),
            'state_province' => (string) ($profile?->state_province ?? ''),
            'post_code' => (string) ($profile?->post_code ?? ''),
            'company_notes' => (string) ($profile?->company_notes ?? ''),
            'formatted_address' => $this->formattedCompanyAddress($profile),
            'address_categories' => $this->addressCategories($profile),
            'terms_label' => (string) ($profile?->terms_label ?? ''),
            'notes_count' => (int) ($customer->marketing_notes_count ?? 0),
            'last_contact_at' => $this->datePayload($profile?->last_contact_at),
        ];
    }

    private function companyTableRow(Customer $customer): array
    {
        $profile = $customer->marketingProfile;
        $contacts = $customer->marketingContacts ?? collect();
        $primaryContact = $contacts->firstWhere('is_primary', true) ?: $contacts->first();
        $aircraft = ($customer->marketingAircraft ?? collect())
            ->map(fn (CustomerAircraft $row) => [
                'id' => $row->plane_id,
                'type' => $row->plane?->type ?? '',
            ])
            ->filter(fn (array $row) => $row['type'] !== '')
            ->values();

        return [
            'id' => $customer->id,
            'name' => (string) $customer->name,
            'country_id' => $profile?->country_id,
            'country' => $this->countryName($profile),
            'company_type' => $profile?->companyType?->name,
            'company_type_id' => $profile?->company_type_id,
            'segment' => $profile?->segment?->name,
            'segment_id' => $profile?->segment_id,
            'lifecycle_status' => (string) ($profile?->lifecycle_status ?? CustomerMarketingProfile::STATUS_EXISTING),
            'lifecycle_label' => $this->lifecycleOptions()[$profile?->lifecycle_status ?? CustomerMarketingProfile::STATUS_EXISTING] ?? 'Existing',
            'aircraft' => $aircraft,
            'aircraft_text' => $aircraft->pluck('type')->implode(', '),
            'primary_contact' => $primaryContact ? $this->contactRow($primaryContact) : null,
            'contacts_count' => (int) ($customer->marketing_contacts_count ?? $contacts->count()),
            'workorders_count' => (int) ($customer->workorders_count ?? 0),
            'next_follow_up_at' => $this->datePayload($profile?->next_follow_up_at),
            'follow_up_state' => $this->followUpState($profile?->next_follow_up_at),
        ];
    }

    private function companyDirectoryFilter(Customer $customer): array
    {
        $profile = $customer->marketingProfile;
        $searchTerms = [
            $customer->name,
            ...array_values($profile?->only(self::COMPANY_PROFILE_SEARCH_FIELDS) ?? []),
            $profile?->getRawOriginal('address_categories'),
            $profile?->countryRef?->name,
            $profile?->countryRef?->alpha2,
        ];

        foreach ($customer->marketingContacts as $contact) {
            array_push($searchTerms, ...array_values($contact->only(self::COMPANY_CONTACT_SEARCH_FIELDS)));
        }
        foreach ($customer->marketingAircraft as $aircraft) {
            $searchTerms[] = $aircraft->plane?->type;
        }

        return [
            'search_terms' => array_values(array_unique(array_filter($searchTerms, fn ($term) => $term !== null && $term !== ''))),
            'legacy_country' => $profile?->country_id === null ? $profile?->country : null,
            'has_profile' => $profile !== null,
        ];
    }

    private function profileRow(?CustomerMarketingProfile $profile): array
    {
        $streetAddress = (string) ($profile?->street_address ?? $profile?->address ?? '');
        $formattedAddress = $this->formattedCompanyAddress($profile);

        return [
            'lifecycle_status' => $profile?->lifecycle_status ?? CustomerMarketingProfile::STATUS_EXISTING,
            'country_id' => $profile?->country_id,
            'country' => $this->countryName($profile),
            'address' => $streetAddress,
            'street_address' => $streetAddress,
            'city' => (string) ($profile?->city ?? ''),
            'state_province' => (string) ($profile?->state_province ?? ''),
            'post_code' => (string) ($profile?->post_code ?? ''),
            'company_notes' => (string) ($profile?->company_notes ?? ''),
            'formatted_address' => $formattedAddress,
            'address_categories' => $this->addressCategories($profile),
            'company_type_id' => $profile?->company_type_id,
            'company_type' => $profile?->companyType?->name,
            'segment_id' => $profile?->segment_id,
            'segment' => $profile?->segment?->name,
            'terms_label' => (string) ($profile?->terms_label ?? ''),
            'owner_user_id' => $profile?->owner_user_id,
            'owner_name' => $profile?->owner?->selection_name,
            'last_contact_at' => $this->datePayload($profile?->last_contact_at),
            'next_follow_up_at' => $this->datePayload($profile?->next_follow_up_at),
        ];
    }

    private function contactRow(CustomerContact $contact): array
    {
        return [
            'id' => $contact->id,
            'first_name' => (string) ($contact->first_name ?? ''),
            'last_name' => (string) ($contact->last_name ?? ''),
            'full_name' => $contact->full_name,
            'position' => (string) ($contact->position ?? ''),
            'email' => (string) ($contact->email ?? ''),
            'email_2' => (string) ($contact->email_2 ?? ''),
            'phone' => (string) ($contact->phone ?? ''),
            'cell_phone' => (string) ($contact->cell_phone ?? ''),
            'contact_type' => (string) ($contact->contact_type ?? ''),
            'is_primary' => (bool) $contact->is_primary,
            'is_active' => (bool) $contact->is_active,
            'sort_order' => (int) $contact->sort_order,
        ];
    }

    private function noteRow(CustomerInteractionNote $note): array
    {
        return [
            'id' => $note->id,
            'contact_id' => $note->contact_id,
            'contact_name' => $note->contact?->full_name ?? '',
            'user_name' => $note->user?->selection_name ?? 'System',
            'subject' => (string) ($note->subject ?? ''),
            'note' => (string) $note->note,
            'interaction_at' => $this->datePayload($note->interaction_at),
            'follow_up_at' => $this->datePayload($note->follow_up_at),
            'follow_up_status' => (string) $note->follow_up_status,
            'reminder_sent_at' => $note->reminder_sent_at?->toIso8601String(),
            'created_at' => $note->created_at?->toIso8601String(),
        ];
    }

    private function workorderRow(Workorder $workorder, ?WorkStage $stage, mixed $stageDate): array
    {
        $media = $workorder->media ?? collect();
        $productionMedia = $media->reject(fn ($item) => $item->collection_name === MarketingWoFile::COLLECTION);
        $pdfCount = $productionMedia->filter(fn ($item) => str_contains((string) $item->mime_type, 'pdf'))->count();
        $imageCount = $productionMedia->filter(fn ($item) => str_starts_with((string) $item->mime_type, 'image/'))->count();
        $marketingFiles = $workorder->marketingFiles ?? collect();
        $currentUserId = (int) auth()->id();
        $unreadMarketingFiles = $marketingFiles->filter(function (MarketingWoFile $file) use ($currentUserId): bool {
            if ((int) $file->uploaded_by_user_id === $currentUserId) {
                return false;
            }

            return ! $file->reads->contains(fn ($read) => (int) $read->user_id === $currentUserId);
        })->count();

        $estimateAmount = $this->moneyPayload($workorder->wo_estimate_amount);
        $estimateDate = $workorder->wo_estimate_date;

        return [
            'id' => $workorder->id,
            'number' => $workorder->number,
            'number_label' => 'W' . $workorder->number,
            'customer_name' => $workorder->customer?->name,
            'received_date' => $this->datePayload($workorder->open_at),
            'stage_date' => $this->datePayload($stage === null ? null : $stageDate),
            'expected_completion_date' => $this->datePayload($workorder->expected_completion_date),
            'ro_number' => (string) ($workorder->customer_po ?? ''),
            'part_number' => (string) ($workorder->unit?->part_number ?? ''),
            'description' => (string) ($workorder->displayDescription() ?? $workorder->description ?? ''),
            'serial_number' => (string) ($workorder->serial_number ?? ''),
            // full plane set of the CMM (multi-plane manuals list every type)
            'aircraft_type' => (string) ($workorder->unit?->manual?->planeTypesLabel() ?? ''),
            'task' => (string) ($workorder->instruction?->name ?? ''),
            'terms' => (string) ($workorder->wo_terms ?? ''),
            'status' => $stage?->name,
            'stage_color' => $stage?->text_color,
            'is_complete' => $workorder->isDone(),
            'estimate_amount' => $estimateAmount,
            'estimate_date' => $this->datePayload($estimateDate),
            'estimate_sent_date' => $this->datePayload($workorder->wo_estimate_sent_at),
            'estimate_date_overdue' => $estimateAmount['value'] !== null
                && $workorder->approve_at === null
                && ($estimateDate?->lte(today()->subDays(5)) ?? false),
            'approval_date' => $this->datePayload($workorder->approve_at),
            'approval_tooltip' => $workorder->approvalTooltip(),
            'sales_invoice_amount' => $this->moneyPayload($workorder->sales_invoice_amount),
            'sales_invoice_date' => $this->datePayload($workorder->sales_invoice_date),
            'sales_invoice_paid_at' => $this->datePayload($workorder->sales_invoice_paid_at),
            'invoice_paid_tooltip' => $workorder->invoicePaidTooltip(),
            'shipping_shipment_at' => $this->datePayload($workorder->shipping_shipment_at),
            'shipping_awb_no' => (string) ($workorder->shipping_awb_no ?? ''),
            'pdf_count' => $pdfCount,
            'image_count' => $imageCount,
            'marketing_file_count' => $marketingFiles->count(),
            'marketing_unread_file_count' => $unreadMarketingFiles,
            'urls' => [
                'open' => route('mains.show', $workorder->id),
                'photos' => route('workorders.photos', $workorder->id),
                'pdfs' => route('workorders.pdfs', $workorder->id),
                'files' => route('marketing.workorders.files.index', $workorder),
            ],
        ];
    }

    private function applyMarketingWorkorderColumnFilters($query, array $filters): void
    {
        $this->applyMarketingWorkorderNumberFilter($query, (string) ($filters['wo_number'] ?? ''));
        $this->applyMarketingWorkorderLikeFilter($query, 'customer_po', (string) ($filters['wo_ro'] ?? ''));
        $this->applyMarketingWorkorderUnitFilter($query, 'part_number', (string) ($filters['wo_part'] ?? ''));
        $this->applyMarketingWorkorderDescriptionFilter($query, (string) ($filters['wo_description'] ?? ''));
        $this->applyMarketingWorkorderLikeFilter($query, 'serial_number', (string) ($filters['wo_serial'] ?? ''));
        $this->applyMarketingWorkorderRelationFilter($query, 'instruction', 'name', (string) ($filters['wo_task'] ?? ''));
        if (!empty($filters['wo_task_ids'])) {
            $query->whereIntegerInRaw('workorders.instruction_id', explode(',', $filters['wo_task_ids']));
        }
        $this->applyMarketingWorkorderLikeFilter($query, 'wo_terms', (string) ($filters['wo_terms'] ?? ''));
        $this->applyMarketingWorkorderMoneyFilter($query, 'wo_estimate_amount', (string) ($filters['wo_estimate'] ?? ''));
        $this->applyMarketingWorkorderMoneyFilter($query, 'sales_invoice_amount', (string) ($filters['wo_invoice'] ?? ''));
        foreach ([
            'wo_received_date' => 'open_at',
            'wo_ecd' => 'expected_completion_date',
            'wo_estimate_date' => 'wo_estimate_date',
            'wo_approval_date' => 'approve_at',
            'wo_invoice_date' => 'sales_invoice_date',
            'wo_invoice_paid' => 'sales_invoice_paid_at',
            'wo_ship_date' => 'shipping_shipment_at',
        ] as $filter => $column) {
            $this->applyMarketingWorkorderDateFilter($query, $column, (string) ($filters[$filter] ?? ''), $filters[$filter.'_op'] ?? null);
        }
        $this->applyMarketingWorkorderLikeFilter($query, 'shipping_awb_no', (string) ($filters['wo_awb'] ?? ''));
    }

    private function applyMarketingWorkorderGlobalSearch($query, string $value, array $stageIds, bool $includeCustomer): void
    {
        $like = '%' . $this->escapeLike($value) . '%';
        $number = $this->workorderNumberSearchValue($value);
        $date = $this->parseSearchDate($value);
        $money = $this->normalizeMoneySearchValue($value);

        $query->where(function ($inner) use ($like, $number, $date, $money, $stageIds, $includeCustomer): void {
            $inner->where('customer_po', 'like', $like)
                ->orWhere('wo_terms', 'like', $like)
                ->orWhere('description', 'like', $like)
                ->orWhere('serial_number', 'like', $like)
                ->orWhere('wo_estimate_date', 'like', $like)
                ->orWhere('approve_at', 'like', $like)
                ->orWhere('sales_invoice_date', 'like', $like)
                ->orWhere('sales_invoice_paid_at', 'like', $like)
                ->orWhere('shipping_shipment_at', 'like', $like)
                ->orWhere('shipping_awb_no', 'like', $like)
                ->orWhereHas('unit', function ($unit) use ($like): void {
                    $unit->where('part_number', 'like', $like)
                        ->orWhere('name', 'like', $like)
                        ->orWhere('description', 'like', $like);
                })
                ->orWhereHas('instruction', fn ($instruction) => $instruction->where('name', 'like', $like));

            if ($includeCustomer) {
                $inner->orWhereHas('customer', fn ($customer) => $customer->where('name', 'like', $like));
            }

            if ($number !== '') {
                $inner->orWhere('number', 'like', '%' . $this->escapeLike($number) . '%');
            }

            if ($date !== null) {
                $inner->orWhereDate('wo_estimate_date', $date)
                    ->orWhereDate('approve_at', $date)
                    ->orWhereDate('sales_invoice_date', $date)
                    ->orWhereDate('sales_invoice_paid_at', $date)
                    ->orWhereDate('shipping_shipment_at', $date);
            }

            if ($money !== '') {
                $moneyLike = '%' . $this->escapeLike($money) . '%';
                $inner->orWhere('wo_estimate_amount', 'like', $moneyLike)
                    ->orWhere('sales_invoice_amount', 'like', $moneyLike);
            }

            if ($stageIds !== []) {
                $inner->orWhereIntegerInRaw('workorders.id', $stageIds);
            }
        });
    }

    private function applyMarketingWorkorderNumberFilter($query, string $value): void
    {
        $number = $this->workorderNumberSearchValue($value);
        if ($number === '') {
            return;
        }

        $query->where('number', 'like', '%' . $this->escapeLike($number) . '%');
    }

    private function applyMarketingWorkorderLikeFilter($query, string $column, string $value): void
    {
        $value = trim($value);
        if ($value === '') {
            return;
        }

        $query->where($column, 'like', '%' . $this->escapeLike($value) . '%');
    }

    private function applyMarketingWorkorderUnitFilter($query, string $column, string $value): void
    {
        $value = trim($value);
        if ($value === '') {
            return;
        }

        $like = '%' . $this->escapeLike($value) . '%';
        $query->whereHas('unit', fn ($unit) => $unit->where($column, 'like', $like));
    }

    private function applyMarketingWorkorderRelationFilter($query, string $relation, string $column, string $value): void
    {
        $value = trim($value);
        if ($value === '') {
            return;
        }

        $like = '%' . $this->escapeLike($value) . '%';
        $query->whereHas($relation, fn ($related) => $related->where($column, 'like', $like));
    }

    private function applyMarketingWorkorderDescriptionFilter($query, string $value): void
    {
        $value = trim($value);
        if ($value === '') {
            return;
        }

        $like = '%' . $this->escapeLike($value) . '%';
        $query->where(function ($inner) use ($like): void {
            $inner->where('description', 'like', $like)
                ->orWhereHas('unit', function ($unit) use ($like): void {
                    $unit->where('name', 'like', $like)
                        ->orWhere('description', 'like', $like);
                });
        });
    }

    private function applyMarketingWorkorderMoneyFilter($query, string $column, string $value): void
    {
        $value = $this->normalizeMoneySearchValue($value);
        if ($value === '') {
            return;
        }

        $query->where($column, 'like', '%' . $this->escapeLike($value) . '%');
    }

    private function applyMarketingWorkorderDateFilter($query, string $column, string $value, ?string $comparison): void
    {
        $value = trim($value);
        if ($value === '') {
            return;
        }

        $date = $this->parseSearchDate($value);
        if ($comparison !== null) {
            $normalized = strtolower(str_replace('.', '/', $value));
            if ($date !== null && ($normalized === $date || $normalized === strtolower(format_project_date($date)))) {
                $query->whereDate($column, self::DATE_COMPARISONS[$comparison], $date);
            }
            return;
        }

        if ($date !== null) {
            $query->whereDate($column, $date);
            return;
        }

        $query->where($column, 'like', '%' . $this->escapeLike($value) . '%');
    }

    private function matchingStageKeys(Collection $stageCatalog, string $value): Collection
    {
        if ($value === '') {
            return collect();
        }

        return $stageCatalog->filter(fn (WorkStage $stage) => mb_stripos($stage->name, $value) !== false)->keys();
    }

    private function workorderIdsForStages(?Collection $stageKeysById, Collection $keys): array
    {
        return $stageKeysById?->filter(fn (?string $key) => $keys->containsStrict($key))->keys()->all() ?? [];
    }

    private function workorderNumberSearchValue(string $value): string
    {
        return preg_replace('/\D+/', '', $value) ?? '';
    }

    private function parseSearchDate(string $value): ?string
    {
        try {
            return parse_project_date($value);
        } catch (\Throwable) {
            return null;
        }
    }

    private function containsSearchText(mixed $haystack, string $needle): bool
    {
        return str_contains(
            strtolower((string) $haystack),
            strtolower(trim($needle))
        );
    }

    private function countryName(?CustomerMarketingProfile $profile): string
    {
        return (string) ($profile?->countryRef?->name ?? $profile?->country ?? '');
    }

    private function formattedCompanyAddress(?CustomerMarketingProfile $profile): string
    {
        if (! $profile) {
            return '';
        }

        $streetAddress = $this->nullableString($profile->street_address ?? $profile->address);
        $cityRegion = collect([
            $this->nullableString($profile->city),
            $this->nullableString($profile->state_province),
        ])->filter()->implode(', ');
        $cityLine = collect([
            $cityRegion !== '' ? $cityRegion : null,
            $this->nullableString($profile->post_code),
        ])->filter()->implode(' ');

        return collect([
            $streetAddress,
            $cityLine !== '' ? $cityLine : null,
            $this->countryName($profile) ?: null,
        ])->filter()->implode("\n");
    }

    private function addressCategories(?CustomerMarketingProfile $profile): array
    {
        $stored = is_array($profile?->address_categories) ? $profile->address_categories : [];
        $base = $this->baseAddressPayload($profile);
        $countryNamesById = collect($stored)
            ->filter(fn ($item): bool => is_array($item) && !empty($item['country_id']))
            ->map(fn (array $item): int => (int) $item['country_id'])
            ->push($base['country_id'] ? (int) $base['country_id'] : null)
            ->filter()
            ->unique()
            ->values()
            ->pipe(fn ($ids): array => $ids->isEmpty()
                ? []
                : Country::query()->whereIn('id', $ids->all())->pluck('name', 'id')->all());

        return collect(self::ADDRESS_CATEGORY_LABELS)
            ->map(function (string $label, string $key) use ($stored, $base, $countryNamesById): array {
                $item = $this->storedAddressCategoryByKey($stored, $key) ?? [];
                $parts = [
                    'country_id' => array_key_exists('country_id', $item) ? $item['country_id'] : $base['country_id'],
                    'country' => array_key_exists('country', $item) ? $item['country'] : $base['country'],
                    'city' => array_key_exists('city', $item) ? $item['city'] : $base['city'],
                    'state_province' => array_key_exists('state_province', $item) ? $item['state_province'] : $base['state_province'],
                    'post_code' => array_key_exists('post_code', $item) ? $item['post_code'] : $base['post_code'],
                    'street_address' => array_key_exists('street_address', $item) ? $item['street_address'] : $base['street_address'],
                ];

                return [
                    'key' => $key,
                    'label' => $label,
                    'country_id' => $parts['country_id'] ? (int) $parts['country_id'] : null,
                    'country' => $this->countryNameFromAddressParts($parts, $countryNamesById),
                    'city' => (string) ($parts['city'] ?? ''),
                    'state_province' => (string) ($parts['state_province'] ?? ''),
                    'post_code' => (string) ($parts['post_code'] ?? ''),
                    'street_address' => (string) ($parts['street_address'] ?? ''),
                    'address' => $this->formattedAddressFromParts($parts, $countryNamesById),
                ];
            })
            ->values()
            ->all();
    }

    private function normalizeAddressCategoriesForStorage(mixed $items, ?CustomerMarketingProfile $profile, array $baseOverrides = []): array
    {
        $base = array_merge($this->baseAddressPayload($profile), $baseOverrides);
        $byKey = [];

        foreach ((array) $items as $item) {
            if (! is_array($item)) {
                continue;
            }

            $key = (string) ($item['key'] ?? '');
            if (! array_key_exists($key, self::ADDRESS_CATEGORY_LABELS)) {
                continue;
            }

            $byKey[$key] = $item;
        }

        return collect(self::ADDRESS_CATEGORY_LABELS)
            ->map(function (string $label, string $key) use ($byKey, $base): array {
                $item = $byKey[$key] ?? [];

                return [
                    'key' => $key,
                    'label' => $label,
                    'country_id' => array_key_exists('country_id', $item)
                        ? ($item['country_id'] ? (int) $item['country_id'] : null)
                        : ($base['country_id'] ? (int) $base['country_id'] : null),
                    'city' => array_key_exists('city', $item) ? $this->nullableString($item['city']) : $this->nullableString($base['city'] ?? null),
                    'state_province' => array_key_exists('state_province', $item) ? $this->nullableString($item['state_province']) : $this->nullableString($base['state_province'] ?? null),
                    'post_code' => array_key_exists('post_code', $item) ? $this->nullableString($item['post_code']) : $this->nullableString($base['post_code'] ?? null),
                    'street_address' => array_key_exists('street_address', $item) ? $this->nullableString($item['street_address']) : $this->nullableString($base['street_address'] ?? null),
                ];
            })
            ->values()
            ->all();
    }

    private function baseAddressPayload(?CustomerMarketingProfile $profile): array
    {
        return [
            'country_id' => $profile?->country_id,
            'country' => $this->countryName($profile),
            'city' => $profile?->city,
            'state_province' => $profile?->state_province,
            'post_code' => $profile?->post_code,
            'street_address' => $profile?->street_address ?? $profile?->address,
        ];
    }

    private function storedAddressCategoryByKey(array $stored, string $key): ?array
    {
        foreach ($stored as $item) {
            if (! is_array($item)) {
                continue;
            }

            if (($item['key'] ?? null) === $key) {
                return $item;
            }
        }

        return null;
    }

    private function formattedAddressFromParts(array $parts, array $countryNamesById = []): string
    {
        $cityRegion = collect([
            $this->nullableString($parts['city'] ?? null),
            $this->nullableString($parts['state_province'] ?? null),
        ])->filter()->implode(', ');

        $cityLine = collect([
            $cityRegion !== '' ? $cityRegion : null,
            $this->nullableString($parts['post_code'] ?? null),
        ])->filter()->implode(' ');

        return collect([
            $this->nullableString($parts['street_address'] ?? null),
            $cityLine !== '' ? $cityLine : null,
            $this->countryNameFromAddressParts($parts, $countryNamesById) ?: null,
        ])->filter()->implode("\n");
    }

    private function countryNameFromAddressParts(array $parts, array $countryNamesById = []): string
    {
        if (!empty($parts['country_id'])) {
            $countryId = (int) $parts['country_id'];

            return (string) ($countryNamesById[$countryId] ?? Country::query()->whereKey($countryId)->value('name') ?? '');
        }

        return (string) ($parts['country'] ?? '');
    }

    private function addressCategoryLabels(): array
    {
        return self::ADDRESS_CATEGORY_LABELS;
    }

    private function countryFilterAliases(Country $country): array
    {
        $aliases = [
            $country->name,
            $country->alpha2,
        ];

        if ($country->alpha2 === 'US') {
            $aliases = array_merge($aliases, ['USA', 'U.S.A.', 'United States of America']);
        }

        if ($country->alpha2 === 'GB') {
            $aliases = array_merge($aliases, ['UK', 'U.K.', 'Great Britain']);
        }

        return collect($aliases)
            ->map(fn ($value): string => strtolower(trim((string) $value)))
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    private function datePayload(mixed $date): array
    {
        if (! $date) {
            return ['iso' => null, 'display' => ''];
        }

        try {
            $carbon = $date instanceof Carbon ? $date : Carbon::parse($date);
        } catch (\Throwable) {
            return ['iso' => null, 'display' => (string) $date];
        }

        return [
            'iso' => $carbon->toDateString(),
            'display' => format_project_date($carbon) ?? $carbon->toDateString(),
        ];
    }

    private function moneyPayload(mixed $value): array
    {
        if ($value === null || $value === '') {
            return ['value' => null, 'display' => ''];
        }

        $amount = (float) $value;
        $formattedValue = number_format($amount, 2, '.', '');
        $decimals = abs($amount - round($amount)) < 0.005 ? 0 : 2;

        return [
            'value' => $formattedValue,
            'display' => '$' . number_format($amount, $decimals, '.', ','),
        ];
    }

    private function followUpState(mixed $date): string
    {
        if (! $date) {
            return 'none';
        }

        try {
            return Carbon::parse($date)->lte(now()->startOfDay()) ? 'due' : 'upcoming';
        } catch (\Throwable) {
            return 'none';
        }
    }

    private function parseDateInput(?string $value, string $field): ?string
    {
        $value = trim((string) $value);

        if ($value === '') {
            return null;
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return $value;
        }

        $parsed = parse_project_date($value);

        if (! $parsed) {
            throw ValidationException::withMessages([$field => 'Invalid date.']);
        }

        return $parsed;
    }

    private function parseMoneyInput(mixed $value, string $field): ?string
    {
        $normalized = $this->normalizeMoneySearchValue((string) $value);

        if ($normalized === '') {
            return null;
        }

        if (! preg_match('/^-?\d+(?:\.\d{1,2})?$/', $normalized)) {
            throw ValidationException::withMessages([$field => 'Invalid amount.']);
        }

        return number_format((float) $normalized, 2, '.', '');
    }

    private function normalizeMoneySearchValue(string $value): string
    {
        return trim(str_replace(['$', ',', ' '], '', $value));
    }

    private function lifecycleOptions(): array
    {
        return [
            CustomerMarketingProfile::STATUS_EXISTING => 'Existing',
            CustomerMarketingProfile::STATUS_POTENTIAL => 'Potential',
            CustomerMarketingProfile::STATUS_INACTIVE => 'Inactive',
        ];
    }

    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }

    private function nullableString(mixed $value): ?string
    {
        $value = trim((string) ($value ?? ''));

        return $value !== '' ? $value : null;
    }

    private function logMarketingActivity(string $event, object $subject, string $description, array $old, array $new): void
    {
        if ($event === 'updated' && $old === $new) {
            return;
        }

        $customer = $subject instanceof Customer
            ? $subject
            : (method_exists($subject, 'customer') ? $subject->customer : null);

        activity('marketing')
            ->causedBy(auth()->user())
            ->performedOn($subject)
            ->event($event)
            ->withProperties([
                'customer' => $customer instanceof Customer ? (string) $customer->name : '',
                'customer_id' => $customer instanceof Customer ? (int) $customer->id : null,
                'old' => $old,
                'new' => $new,
            ])
            ->log($description);
    }

    private function customerAuditSnapshot(Customer $customer): array
    {
        $customer->loadMissing([
            'marketingProfile.companyType',
            'marketingProfile.segment',
            'marketingProfile.owner',
            'marketingProfile.countryRef',
            'marketingAircraft.plane',
        ]);

        $profile = $customer->marketingProfile;

        return [
            'company' => (string) $customer->name,
            'status' => $this->lifecycleOptions()[$profile?->lifecycle_status ?? CustomerMarketingProfile::STATUS_EXISTING] ?? (string) ($profile?->lifecycle_status ?? ''),
            'country' => $this->countryName($profile),
            'street address' => (string) ($profile?->street_address ?? $profile?->address ?? ''),
            'city' => (string) ($profile?->city ?? ''),
            'state/province' => (string) ($profile?->state_province ?? ''),
            'post code' => (string) ($profile?->post_code ?? ''),
            'company notes' => (string) ($profile?->company_notes ?? ''),
            'type' => (string) ($profile?->companyType?->name ?? ''),
            'segment' => (string) ($profile?->segment?->name ?? ''),
            'terms' => (string) ($profile?->terms_label ?? ''),
            'owner' => (string) ($profile?->owner?->selection_name ?? ''),
            'aircraft' => $this->aircraftAuditLabel($customer),
            'last contact' => $this->dateAuditLabel($profile?->last_contact_at),
            'next follow-up' => $this->dateAuditLabel($profile?->next_follow_up_at),
        ];
    }

    private function contactAuditSnapshot(CustomerContact $contact): array
    {
        $contact->loadMissing('customer');

        return [
            'company' => (string) ($contact->customer?->name ?? ''),
            'contact' => $this->contactAuditLabel($contact),
            'first name' => (string) ($contact->first_name ?? ''),
            'last name' => (string) ($contact->last_name ?? ''),
            'position' => (string) ($contact->position ?? ''),
            'email' => (string) ($contact->email ?? ''),
            'email 2' => (string) ($contact->email_2 ?? ''),
            'phone' => (string) ($contact->phone ?? ''),
            'cell phone' => (string) ($contact->cell_phone ?? ''),
            'contact type' => (string) ($contact->contact_type ?? ''),
            'primary' => $contact->is_primary ? 'yes' : 'no',
            'active' => $contact->is_active ? 'yes' : 'no',
        ];
    }

    private function noteAuditSnapshot(CustomerInteractionNote $note): array
    {
        $note->loadMissing(['customer', 'contact', 'user']);

        return [
            'company' => (string) ($note->customer?->name ?? ''),
            'contact' => $note->contact ? $this->contactAuditLabel($note->contact) : '',
            'author' => (string) ($note->user?->selection_name ?? 'System'),
            'subject line' => (string) ($note->subject ?? ''),
            'note' => (string) $note->note,
            'interaction date' => $this->dateAuditLabel($note->interaction_at),
            'follow-up date' => $this->dateAuditLabel($note->follow_up_at),
            'follow-up status' => (string) $note->follow_up_status,
        ];
    }

    private function aircraftAuditLabel(Customer $customer): string
    {
        $customer->loadMissing('marketingAircraft.plane');

        return $customer->marketingAircraft
            ->map(fn (CustomerAircraft $row) => (string) ($row->plane?->type ?? ''))
            ->filter()
            ->sort()
            ->values()
            ->implode(', ');
    }

    private function contactAuditLabel(CustomerContact $contact): string
    {
        $name = trim($contact->full_name);
        $email = trim((string) $contact->email);

        if ($name !== '' && $email !== '') {
            return "{$name} <{$email}>";
        }

        return $name !== '' ? $name : $email;
    }

    private function dateAuditLabel(mixed $date): string
    {
        $payload = $this->datePayload($date);

        return (string) ($payload['display'] ?? '');
    }
}
