<?php

namespace App\Services;

use App\Models\NotificationEventRule;
use App\Models\User;
use App\Models\Workorder;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class NotificationEventRuleResolver
{
    public function activeRules(string $eventKey): Collection
    {
        return NotificationEventRule::query()
            ->with('recipients')
            ->where('event_key', $eventKey)
            ->where('enabled', true)
            ->orderBy('name')
            ->orderBy('id')
            ->get();
    }

    public function recipients(NotificationEventRule $rule, mixed $subject, array $message): Collection
    {
        $users = collect();

        foreach ($rule->recipients as $recipient) {
            $value = (string) $recipient->recipient_value;

            if ($recipient->recipient_type === 'user') {
                $user = User::find((int) $value);
                if ($user) {
                    $users->push($user);
                }
                continue;
            }

            if ($recipient->recipient_type === 'role') {
                $users = $users->merge(
                    User::query()
                        ->where('role_id', (int) $value)
                        ->get()
                );
                continue;
            }

            if ($recipient->recipient_type === 'dynamic') {
                $users = $users->merge($this->dynamicRecipients($value, $subject, $message));
            }
        }

        if ($rule->exclude_actor) {
            $actorId = $this->actorId($message);
            if ($actorId > 0) {
                $users = $users->reject(fn (User $user) => (int) $user->id === $actorId);
            }
        }

        return $users
            ->filter()
            ->unique('id')
            ->values();
    }

    public function emailAddresses(NotificationEventRule $rule, array $message): Collection
    {
        $addresses = $rule->recipients->where('recipient_type', 'email')->pluck('recipient_value');
        $actorId = $this->actorId($message);

        if ($addresses->isNotEmpty() && $rule->exclude_actor && $actorId > 0) {
            $actorAddress = User::query()->whereKey($actorId)->value('email');
            if ($actorAddress) {
                $addresses = $addresses->reject(fn (string $address) => strcasecmp($address, $actorAddress) === 0);
            }
        }

        return $addresses;
    }

    public function canReceiveEventNotification(User $recipient, array $message): bool
    {
        $prefs = $recipient->notification_prefs ?? [];
        if (! empty($prefs['mute_all'])) {
            return false;
        }

        $mutedWorkorders = $prefs['muted_workorders'] ?? [];
        $mutedWorkorders = array_map('intval', is_array($mutedWorkorders) ? $mutedWorkorders : []);
        if ($mutedWorkorders === []) {
            return true;
        }

        // The UI saves WO numbers. Earlier preferences can also contain internal IDs.
        $workorderId = (int) (Arr::get($message, 'ui.workorder.id') ?? Arr::get($message, 'payload.workorder_id'));
        $workorderNumber = (int) (Arr::get($message, 'ui.workorder.no') ?? Arr::get($message, 'payload.workorder_no'));

        return ! ($workorderId && in_array($workorderId, $mutedWorkorders, true))
            && ! ($workorderNumber && in_array($workorderNumber, $mutedWorkorders, true));
    }

    private function actorId(array $message): int
    {
        return (int) (
            $message['fromUserId']
            ?? $message['from_user_id']
            ?? $message['by_user_id']
            ?? Arr::get($message, 'ui.actor.id')
            ?? 0
        );
    }

    protected function dynamicRecipients(string $key, mixed $subject, array $message): Collection
    {
        $users = collect();

        if ($key === 'tdr_process_user' && ! empty($subject->user_id)) {
            $user = User::find((int) $subject->user_id);
            if ($user) {
                $users->push($user);
            }
        }

        if ($key === 'tdr_process_user' && ! empty($subject->traveler_overdue_user_ids)) {
            $users = $users->merge(
                User::query()
                    ->whereIn('id', array_map('intval', (array) $subject->traveler_overdue_user_ids))
                    ->get()
            );
        }

        if ($key === 'process_notify_user' && $subject?->processName?->notifyUser) {
            $users->push($subject->processName->notifyUser);
        }

        if ($key === 'workorder_technician' || $key === 'assigned_user') {
            $workorder = $subject instanceof Workorder
                ? $subject
                : ($subject?->tdr?->workorder ?? $subject?->workorder);
            $user = $workorder?->user_id ? User::find((int) $workorder->user_id) : null;
            if ($user) {
                $users->push($user);
            }
        }

        if ($key === 'previous_date_start_user') {
            $userId = (int) (
                Arr::get($message, 'payload.previous_date_start_user_id')
                ?? Arr::get($message, 'ui.process.previous_date_start_user_id')
                ?? 0
            );
            $user = $userId > 0 ? User::find($userId) : null;
            if ($user) {
                $users->push($user);
            }
        }

        if ($key === 'next_date_start_user') {
            $userId = (int) (
                Arr::get($message, 'payload.next_date_start_user_id')
                ?? Arr::get($message, 'ui.process.next_date_start_user_id')
                ?? 0
            );
            $user = $userId > 0 ? User::find($userId) : null;
            if ($user) {
                $users->push($user);
            }
        }

        if ($key === 'draft_creator') {
            $actorId = (int) (
                $message['fromUserId']
                ?? $message['from_user_id']
                ?? $message['by_user_id']
                ?? Arr::get($message, 'ui.actor.id')
                ?? 0
            );
            $user = $actorId > 0 ? User::find($actorId) : null;
            if ($user) {
                $users->push($user);
            }
        }

        if ($key === 'system_admins') {
            $users = $users->merge(
                User::query()
                    ->where('is_admin', true)
                    ->whereHas('role', fn ($query) => $query->where('name', 'Admin'))
                    ->get()
            );
        }

        if ($key === 'birthday_user' && $subject instanceof User) {
            $users->push($subject);
        }

        if ($key === 'all_users') {
            $users = $users->merge(User::query()->get());
        }

        return $users;
    }

    public function renderMessage(NotificationEventRule $rule, array $message): array
    {
        $vars = $this->variables($message);

        $title = $rule->title_template ?: ($message['title'] ?? null);
        $text = $rule->message_template ?: ($message['text'] ?? '');

        $message['title'] = $this->renderTemplate($title, $vars);
        $message['text'] = $this->renderTemplate($text, $vars);
        $message['severity'] = $rule->severity ?: ($message['severity'] ?? 'info');
        $message['event_rule_id'] = $rule->id;

        return $message;
    }

    public function renderEmail(NotificationEventRule $rule, array $message): array
    {
        return $this->emailContent($rule, $message, $this->variables($message));
    }

    public function previewEmail(NotificationEventRule $rule, array $event): array
    {
        $vars = [
            'event' => $rule->event_key,
            'type' => $event['default_severity'],
            'workorder_id' => '123',
            'workorder_no' => '108001',
            'actor_name' => 'Alex Morgan',
            'owner_name' => 'Jordan Lee',
            'process_name' => 'Inspection',
            'previous_process_name' => 'Cleaning',
            'part_number' => '12345-01',
            'serial_number' => 'SN-001',
            'customer_name' => 'Example Aviation',
            'start_date' => '20/Nov/2026',
            'std_days' => '5',
            'overdue_days' => '2',
            'birthday_user_name' => 'Taylor Smith',
            'birthday_age' => '30',
            'manual_number' => '32-10-01',
            'manual_title' => 'Landing Gear CMM',
            'manual_revision_date' => '01/Nov/2026',
            'manual_last_checked_at' => '15/Nov/2026',
            'manual_next_due_at' => '30/Nov/2026',
            'manual_days_until_due' => '2',
            'shipping_changed_fields' => 'AWB No.',
        ];
        $message = [
            'title' => $this->renderTemplate($rule->title_template ?: $event['default_title'], $vars),
            'text' => $this->renderTemplate($rule->message_template ?: $event['default_message'], $vars),
        ];
        $mail = $this->emailContent($rule, $message, $vars);
        $mail['html'] ??= NotificationEventEmailTemplate::plainPreview($mail['body']);

        return $mail;
    }

    private function emailContent(NotificationEventRule $rule, array $message, array $vars): array
    {
        $subject = $rule->email_subject_template !== null
            ? $this->renderTemplate($rule->email_subject_template, $vars)
            : ($message['title'] ?? '');
        $body = $rule->email_body_template !== null
            ? $this->renderTemplate($rule->email_body_template, $vars)
            : ($message['text'] ?? '');

        $runs = $rule->email_body_rich_template;
        $html = $runs && implode('', array_column($runs, 'text')) === $rule->email_body_template
            ? NotificationEventEmailTemplate::render($rule->email_body_template, $runs, $vars)
            : null;

        return [
            'subject' => Str::limit(trim(preg_replace('/[\r\n]+/', ' ', $subject)) ?: 'Notification', 255, ''),
            'body' => $body,
            'html' => $html,
        ];
    }

    protected function renderTemplate(?string $template, array $vars): ?string
    {
        if ($template === null) {
            return null;
        }

        return preg_replace_callback(NotificationEventEmailTemplate::VARIABLE_PATTERN, function ($match) use ($vars) {
            return (string) ($vars[$match[1]] ?? '');
        }, $template);
    }

    protected function variables(array $message): array
    {
        return [
            'event' => (string) ($message['event'] ?? ''),
            'type' => (string) ($message['type'] ?? ''),
            'workorder_id' => (string) (Arr::get($message, 'ui.workorder.id') ?? Arr::get($message, 'payload.workorder_id') ?? ''),
            'workorder_no' => (string) (Arr::get($message, 'ui.workorder.no') ?? Arr::get($message, 'payload.workorder_no') ?? ''),
            'owner_name' => (string) (Arr::get($message, 'ui.workorder.owner_name') ?? ''),
            'process_name' => (string) (Arr::get($message, 'ui.process.name') ?? ''),
            'previous_process_name' => (string) (Arr::get($message, 'ui.process.previous_name') ?? Arr::get($message, 'payload.previous_process_name') ?? ''),
            'detail_label' => (string) (Arr::get($message, 'ui.part.label') ?? Arr::get($message, 'payload.detail_label') ?? ''),
            'part_name' => (string) (Arr::get($message, 'ui.part.name') ?? Arr::get($message, 'payload.part_name') ?? ''),
            'part_number' => (string) (Arr::get($message, 'ui.part.number') ?? Arr::get($message, 'payload.part_number') ?? ''),
            'serial_number' => (string) (Arr::get($message, 'ui.unit.serial_number') ?? Arr::get($message, 'payload.serial_number') ?? ''),
            'customer_name' => (string) (Arr::get($message, 'ui.customer.name') ?? ''),
            'start_date' => (string) (Arr::get($message, 'ui.dates.start') ?? ''),
            'std_days' => (string) (Arr::get($message, 'ui.std_days') ?? ''),
            'overdue_days' => (string) (Arr::get($message, 'ui.overdue_days') ?? ''),
            'actor_name' => (string) (Arr::get($message, 'ui.actor.name') ?? $message['by_user_name'] ?? $message['fromName'] ?? $message['from_name'] ?? ''),
            'birthday_user_name' => (string) (Arr::get($message, 'ui.birthday.user.name') ?? ''),
            'birthday_age' => (string) (Arr::get($message, 'ui.birthday.age') ?? ''),
            'manual_number' => (string) (Arr::get($message, 'ui.manual.number') ?? Arr::get($message, 'payload.manual_number') ?? ''),
            'manual_title' => (string) (Arr::get($message, 'ui.manual.title') ?? Arr::get($message, 'payload.manual_title') ?? ''),
            'manual_revision_date' => (string) (Arr::get($message, 'ui.manual.revision_date') ?? Arr::get($message, 'payload.manual_revision_date') ?? ''),
            'manual_last_checked_at' => (string) (Arr::get($message, 'ui.manual.last_checked_at') ?? Arr::get($message, 'payload.manual_last_checked_at') ?? ''),
            'manual_next_due_at' => (string) (Arr::get($message, 'ui.manual.next_due_at') ?? Arr::get($message, 'payload.manual_next_due_at') ?? ''),
            'manual_days_until_due' => (string) (Arr::get($message, 'ui.manual.days_until_due') ?? Arr::get($message, 'payload.manual_days_until_due') ?? ''),
            'shipping_changed_fields' => (string) (Arr::get($message, 'ui.shipping.changed_fields_label') ?? Arr::get($message, 'payload.shipping_changed_fields_label') ?? ''),
        ];
    }
}
