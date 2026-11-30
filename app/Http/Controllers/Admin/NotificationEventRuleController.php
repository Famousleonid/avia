<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\NotificationEventRule;
use App\Models\NotificationEventEmail;
use App\Models\Role;
use App\Models\User;
use App\Services\NotificationEventEmailTemplate;
use App\Services\NotificationEventRegistry;
use App\Services\NotificationEventRuleResolver;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class NotificationEventRuleController extends Controller
{
    public function __construct(
        protected NotificationEventRegistry $registry,
    ) {}

    public function index()
    {
        abort_unless(auth()->user()?->roleIs('Admin'), 403);

        $rules = NotificationEventRule::query()
            ->with('recipients')
            ->orderBy('event_key')
            ->orderBy('name')
            ->get();
        $rulesByEvent = $rules->groupBy('event_key')->map(fn ($group) => $group->first());

        $roles = Role::query()->orderBy('name')->get(['id', 'name']);
        $users = User::query()->withoutReviewAccounts()->orderBy('name')->get(['id', 'name', 'selection_name_order', 'email'])
            ->sortBy(fn (User $user) => mb_strtolower($user->selection_name))
            ->values();
        $events = $this->registry->all();

        return view('admin.notification_rules.index', compact('rules', 'rulesByEvent', 'roles', 'users', 'events'));
    }

    public function previewEmail(Request $request, NotificationEventRuleResolver $resolver)
    {
        abort_unless($request->user()?->roleIs('Admin'), 403);

        $data = NotificationEventEmailTemplate::validated($request->validate([
            'event_key' => ['required', Rule::in($this->registry->keys())],
            'title_template' => ['nullable', 'string', 'max:255'],
            'message_template' => ['nullable', 'string', 'max:2000'],
            ...$this->emailTemplateRules(),
        ]));
        $rule = new NotificationEventRule($data);

        return response()->json($resolver->previewEmail($rule, $this->registry->get($rule->event_key)));
    }

    public function store(Request $request)
    {
        abort_unless(auth()->user()?->roleIs('Admin'), 403);

        $data = $this->validated($request);
        $rule = DB::transaction(function () use ($request, $data): NotificationEventRule {
            $rule = NotificationEventRule::query()->lockForUpdate()->firstOrNew(['event_key' => $data['event_key']]);
            $this->saveRule($rule, $request, $data);

            return $rule;
        });

        return $this->savedRuleResponse($request, $rule, 'Notification updated.');
    }

    public function update(Request $request, NotificationEventRule $notificationRule)
    {
        abort_unless(auth()->user()?->roleIs('Admin'), 403);

        $data = $this->validated($request);
        $rule = DB::transaction(function () use ($notificationRule, $request, $data): NotificationEventRule {
            $rule = NotificationEventRule::query()->lockForUpdate()->findOrFail($notificationRule->getKey());
            $this->saveRule($rule, $request, $data);

            return $rule;
        });

        return $this->savedRuleResponse($request, $rule, 'Notification rule updated.');
    }

    private function savedRuleResponse(Request $request, NotificationEventRule $rule, string $message)
    {
        if ($request->expectsJson()) {
            return response()->json([
                'saved' => true,
                'update_url' => route('admin.notification-rules.update', $rule),
                'enabled' => $rule->enabled,
                'message' => $message,
            ]);
        }

        return redirect()
            ->route('admin.notification-rules.index', ['event' => $rule->event_key])
            ->with('success', $message);
    }

    public function destroy(NotificationEventRule $notificationRule)
    {
        abort_unless(auth()->user()?->roleIs('Admin'), 403);

        $notificationRule->load('recipients');
        $before = $this->ruleSnapshot($notificationRule);
        $this->logRuleChange($notificationRule, 'deleted', $before, null);
        $notificationRule->delete();

        return redirect()
            ->route('admin.notification-rules.index')
            ->with('success', 'Notification reset.');
    }

    protected function validated(Request $request): array
    {
        $eventKeys = $this->registry->keys();
        $repeatPolicies = ['event_default', 'once', 'daily', 'minutes'];
        $severities = ['info', 'success', 'warning', 'danger'];
        $eventKey = (string) $request->input('event_key');
        $eventMeta = $this->registry->get($eventKey) ?? [];

        $data = $request->validate([
            'event_key' => ['required', Rule::in($eventKeys)],
            'name' => ['nullable', 'string', 'max:255'],
            'enabled' => ['nullable', 'boolean'],
            'severity' => ['nullable', Rule::in($severities)],
            'repeat_policy' => ['nullable', Rule::in($repeatPolicies)],
            'repeat_every_minutes' => ['nullable', 'integer', 'min:1', 'max:43200'],
            'title_template' => ['nullable', 'string', 'max:255'],
            'message_template' => ['nullable', 'string', 'max:2000'],
            ...$this->emailTemplateRules(),
            'respect_user_preferences' => ['nullable', 'boolean'],
            'exclude_actor' => ['nullable', 'boolean'],
            'recipient_roles' => ['nullable', 'array'],
            'recipient_roles.*' => ['integer', 'exists:roles,id'],
            'recipient_users' => ['nullable', 'array'],
            'recipient_users.*' => ['integer', 'exists:users,id'],
            'recipient_dynamic' => ['nullable', 'array'],
            'recipient_dynamic.*' => ['string', 'max:120'],
            'recipient_email_addresses' => ['sometimes', 'nullable', 'string', 'max:16000'],
        ]);

        if (array_key_exists('recipient_email_addresses', $data)) {
            $data['recipient_email_addresses'] = $this->parseEmailAddresses((string) $data['recipient_email_addresses']);
        }
        $data['enabled'] = $request->boolean('enabled');
        $data['severity'] = $data['severity'] ?? ($eventMeta['default_severity'] ?? 'info');
        $data['repeat_policy'] = $data['repeat_policy'] ?? 'event_default';
        $data['title_template'] = $data['title_template'] ?? ($eventMeta['default_title'] ?? null);
        $data['message_template'] = $data['message_template'] ?? ($eventMeta['default_message'] ?? null);
        $data['respect_user_preferences'] = $request->boolean('respect_user_preferences', true);
        $data['exclude_actor'] = $request->boolean('exclude_actor', true);
        $data['repeat_every_minutes'] = $data['repeat_policy'] === 'minutes'
            ? (int) $data['repeat_every_minutes']
            : null;
        unset($data['recipient_roles'], $data['recipient_users'], $data['recipient_dynamic']);

        return NotificationEventEmailTemplate::validated($data);
    }

    private function emailTemplateRules(): array
    {
        return [
            'email_subject_template' => ['sometimes', 'nullable', 'string', 'max:255', 'not_regex:/[\r\n]/'],
            'email_body_template' => ['sometimes', 'nullable', 'string', 'max:10000'],
            'email_body_rich_template' => ['sometimes', 'nullable', 'string', 'max:200000', 'json'],
        ];
    }

    private function parseEmailAddresses(string $list): array
    {
        $addresses = [];

        foreach (preg_split('/[\r\n,;]+/', $list, -1, PREG_SPLIT_NO_EMPTY) as $value) {
            $address = trim($value);
            if ($address === '') {
                continue;
            }
            if (strlen($address) > 254 || ! filter_var($address, FILTER_VALIDATE_EMAIL)) {
                throw ValidationException::withMessages([
                    'recipient_email_addresses' => "Enter a valid email address instead of \"{$address}\".",
                ]);
            }
            $addresses[strtolower($address)] ??= $address;
        }

        return array_values($addresses);
    }

    private function saveRule(NotificationEventRule $rule, Request $request, array $data): void
    {
        $before = $rule->exists ? $this->ruleSnapshot($rule->load('recipients')) : null;
        $emails = Arr::pull($data, 'recipient_email_addresses');
        if (array_key_exists('email_body_template', $data) && ! array_key_exists('email_body_rich_template', $data)
            && $data['email_body_template'] !== $rule->email_body_template) {
            $data['email_body_rich_template'] = null;
        }
        $rule->fill($data);
        $rule->created_by = $rule->created_by ?: auth()->id();
        $rule->updated_by = auth()->id();
        $rule->save();
        $this->syncRecipients($rule, $request, $emails);
        $rule->load('recipients');

        $pendingEmails = NotificationEventEmail::query()->where('notification_event_rule_id', $rule->id)->whereNull('sent_at');
        if (! $rule->enabled) {
            $pendingEmails->delete();
        } elseif ($emails !== null) {
            $pendingEmails->whereNotIn('recipient_address', $emails)->delete();
        }

        $this->logRuleChange($rule, $before === null ? 'created' : 'updated', $before, $this->ruleSnapshot($rule));
    }

    protected function syncRecipients(NotificationEventRule $rule, Request $request, ?array $emails): void
    {
        $rows = [];
        $types = ['role', 'user', 'dynamic'];

        foreach ((array) $request->input('recipient_roles', []) as $roleId) {
            if ($roleId !== '') {
                $rows[] = ['recipient_type' => 'role', 'recipient_value' => (string) (int) $roleId];
            }
        }

        foreach ((array) $request->input('recipient_users', []) as $userId) {
            if ($userId !== '') {
                $rows[] = ['recipient_type' => 'user', 'recipient_value' => (string) (int) $userId];
            }
        }

        $allowedDynamic = array_keys($this->registry->get($rule->event_key)['dynamic_recipients'] ?? []);
        foreach ((array) $request->input('recipient_dynamic', []) as $dynamic) {
            if (in_array($dynamic, $allowedDynamic, true)) {
                $rows[] = ['recipient_type' => 'dynamic', 'recipient_value' => $dynamic];
            }
        }

        if ($emails !== null) {
            $types[] = 'email';
            foreach ($emails as $email) {
                $rows[] = ['recipient_type' => 'email', 'recipient_value' => $email];
            }
        }

        $rule->recipients()->whereIn('recipient_type', $types)->delete();
        foreach (collect($rows)->unique(fn ($row) => $row['recipient_type'] . ':' . $row['recipient_value']) as $row) {
            $rule->recipients()->create($row);
        }
    }

    protected function ruleSnapshot(NotificationEventRule $rule): array
    {
        return [
            'event_key' => $rule->event_key,
            'name' => $rule->name,
            'enabled' => (bool) $rule->enabled,
            'respect_user_preferences' => (bool) $rule->respect_user_preferences,
            'exclude_actor' => (bool) $rule->exclude_actor,
            'email_subject_template' => $rule->email_subject_template,
            'email_body_template' => $rule->email_body_template,
            'email_body_rich_template' => $rule->email_body_rich_template,
            'recipients' => $rule->recipients
                ->map(fn ($recipient) => [
                    'type' => $recipient->recipient_type,
                    'value' => (string) $recipient->recipient_value,
                ])
                ->sortBy(fn ($recipient) => $recipient['type'] . ':' . $recipient['value'])
                ->values()
                ->all(),
        ];
    }

    protected function logRuleChange(NotificationEventRule $rule, string $event, ?array $before, ?array $after): void
    {
        activity('notification_rules')
            ->causedBy(auth()->user())
            ->performedOn($rule)
            ->event($event)
            ->withProperties(array_filter([
                'before' => $before,
                'after' => $after,
            ], fn ($value) => $value !== null))
            ->log('notification_rule_' . $event);
    }
}
