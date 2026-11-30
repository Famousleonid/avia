<?php

namespace Tests\Feature;

use App\Models\Component;
use App\Models\EventLog;
use App\Models\NotificationEventEmail;
use App\Models\NotificationEventRule;
use App\Models\ProcessName;
use App\Models\Tdr;
use App\Models\TdrProcess;
use App\Models\Unit;
use App\Models\WorkorderStdProcess;
use App\Notifications\NewMessageNotification;
use App\Services\Events\BirthdayInTwoDaysEvent;
use App\Services\Events\BirthdayTodayEvent;
use App\Services\Events\EventDefinition;
use App\Services\Events\EventRunner;
use App\Services\Events\ProcessReadyForNextReminderEvent;
use App\Services\Events\TdrProcessOverdueStartEvent;
use App\Services\WorkorderNotifyService;
use App\Services\NotificationEventEmailDelivery;
use App\Services\NotificationEventRuleResolver;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Mail;
use Spatie\Activitylog\Models\Activity;
use Tests\BuildsDomainData;
use Tests\TestCase;

class NotificationRulesTest extends TestCase
{
    use DatabaseTransactions;
    use BuildsDomainData;

    public function test_event_email_form_validates_addresses_and_preserves_them_for_legacy_updates(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $saved = $this->actingAs($admin)->postJson(route('admin.notification-rules.store'), [
            'event_key' => 'workorder.shipping_log_updated',
            'enabled' => 1,
            'recipient_dynamic' => ['workorder_technician'],
            'recipient_email_addresses' => "one@example.test\nTWO@example.test;one@example.test, two@example.test",
            'email_subject_template' => 'Shipping {workorder_no}',
            'email_body_template' => "Current owner: {owner_name}\n{shipping_changed_fields}",
        ])->assertOk()->assertJson(['saved' => true]);

        $rule = NotificationEventRule::where('event_key', 'workorder.shipping_log_updated')->firstOrFail();
        $route = route('admin.notification-rules.update', $rule);
        $saved->assertJsonPath('update_url', $route)->assertJsonPath('enabled', true);
        $emails = fn () => $rule->recipients()->where('recipient_type', 'email')->orderBy('id')->pluck('recipient_value')->all();
        $this->assertSame(['one@example.test', 'TWO@example.test'], $emails());
        $this->assertSame('Shipping {workorder_no}', $rule->email_subject_template);
        $this->assertSame("Current owner: {owner_name}\n{shipping_changed_fields}", $rule->email_body_template);

        $data = ['event_key' => $rule->event_key, 'enabled' => 1, 'recipient_dynamic' => ['workorder_technician']];
        $this->putJson($route, $data + ['recipient_email_addresses' => "one@example.test\nbroken-address"])
            ->assertUnprocessable()->assertJsonValidationErrors('recipient_email_addresses');
        $this->assertSame(['one@example.test', 'TWO@example.test'], $emails());

        $this->put($route, $data)->assertRedirect(route('admin.notification-rules.index', ['event' => $rule->event_key]));
        $this->assertSame(['one@example.test', 'TWO@example.test'], $emails());
        $this->assertSame('Shipping {workorder_no}', $rule->fresh()->email_subject_template);
        $this->putJson($route, array_replace($data, ['enabled' => 0, 'recipient_email_addresses' => '']))
            ->assertOk()->assertJsonPath('update_url', $route)->assertJsonPath('enabled', false);
        $this->assertSame([], $emails());
    }

    public function test_rich_email_preview_and_delivery_share_safe_formatting_and_plain_text(): void
    {
        config(['mail.default' => 'array', 'mail.from.address' => 'info@aviatechnik.ca']);
        $admin = $this->createUserWithRole('Admin');
        $this->actingAs($admin);
        $event = 'workorder.approved';
        $workorder = $this->createWorkorder();
        $runs = [
            ['text' => 'Approved {work', 'color' => '#1d4ed8', 'size' => 24, 'bold' => true],
            ['text' => "order_no}\n", 'bold' => false],
            ['text' => '<img src=https://example.test/image> & {actor_name}'],
        ];
        $draft = [
            'event_key' => $event,
            'email_subject_template' => 'Approved WO {workorder_no}',
            'email_body_rich_template' => json_encode($runs),
        ];
        $previewRoute = route('admin.notification-rules.email-preview');
        $before = NotificationEventRule::where('event_key', $event)->first();
        $preview = $this->postJson($previewRoute, $draft)
            ->assertOk()->assertJsonPath('subject', 'Approved WO 108001')->json();
        $this->assertSame($before?->getAttributes(), NotificationEventRule::where('event_key', $event)->first()?->getAttributes());
        $this->assertDatabaseMissing('notification_event_emails', ['event_key' => $event]);
        $this->assertStringContainsString('style="color:#1d4ed8;font-size:24px;font-weight:700">Approved 108001</span>', $preview['html']);
        $this->assertStringContainsString('&lt;img src=https://example.test/image&gt; &amp; Alex Morgan', $preview['html']);
        $this->assertStringNotContainsString('<img ', $preview['html']);
        $this->assertSame("Approved 108001\n<img src=https://example.test/image> & Alex Morgan", $preview['body']);

        $bad = $draft;
        $bad['email_body_rich_template'] = json_encode([['text' => 'Invalid color', 'color' => 'red; background: orange']]);
        $this->postJson($previewRoute, $bad)->assertUnprocessable()
            ->assertJsonValidationErrors('email_body_rich_template.0.color');

        $this->postJson(route('admin.notification-rules.store'), $draft + [
            'enabled' => 1,
            'recipient_email_addresses' => 'rich@example.test',
        ])->assertOk();
        $rule = NotificationEventRule::where('event_key', $event)->firstOrFail();
        $this->assertEquals($runs, $rule->email_body_rich_template);
        $this->assertSame(implode('', array_column($runs, 'text')), $rule->email_body_template);

        $delivery = app(NotificationEventEmailDelivery::class);
        $delivery->enqueue($rule, $workorder, [
            'ui' => ['workorder' => ['no' => '108001'], 'actor' => ['name' => 'Alex Morgan']],
        ]);
        $this->assertSame(1, $delivery->sendDue());
        $email = Mail::mailer('array')->getSymfonyTransport()->messages()->first()->getOriginalMessage();
        $this->assertSame($preview['subject'], $email->getSubject());
        $this->assertSame($preview['body'], $email->getTextBody());
        $this->assertSame($preview['html'], $email->getHtmlBody());

        $this->flushSession();
        $this->actingAs($this->createUserWithRole('Technician'))->postJson($previewRoute, $draft)->assertForbidden();
    }

    public function test_shipping_email_uses_global_sender_and_current_workorder_owner(): void
    {
        Notification::fake();
        config(['mail.default' => 'array', 'mail.from.address' => 'info@aviatechnik.ca', 'mail.from.name' => 'AVIA']);
        $actor = $this->createUserWithRole('Shipping');
        $previous = $this->createUserWithRole('Technician');
        $owner = $this->createUserWithRole('Technician', ['name' => 'Current Owner']);
        $workorder = $this->createWorkorder(['user_id' => $previous->id]);
        $workorder->load('user');
        $workorder->update(['user_id' => $owner->id]);
        $rule = $this->createRule('workorder.shipping_log_updated', [
            ['type' => 'dynamic', 'value' => 'workorder_technician'],
            ['type' => 'email', 'value' => 'external@example.test'],
            ['type' => 'email', 'value' => $actor->email],
        ], [
            'email_subject_template' => 'Shipping {workorder_no}',
            'email_body_template' => "Owner: {owner_name}\n{shipping_changed_fields}",
            'exclude_actor' => true,
        ]);

        app(WorkorderNotifyService::class)->shippingLogUpdated(
            $workorder->fresh(), $actor->id, $actor->name, ['shipping_awb_no']
        );
        Notification::assertSentTo($owner, NewMessageNotification::class);
        Notification::assertNotSentTo($previous, NewMessageNotification::class);
        $this->assertSame(1, NotificationEventEmail::where('notification_event_rule_id', $rule->id)->count());

        $delivery = app(NotificationEventEmailDelivery::class);
        $this->assertSame(1, $delivery->sendDue());
        $this->assertSame(0, $delivery->sendDue());
        $messages = Mail::mailer('array')->getSymfonyTransport()->messages();
        $this->assertCount(1, $messages);
        $email = $messages->first()->getOriginalMessage();
        $this->assertSame('info@aviatechnik.ca', $email->getFrom()[0]->getAddress());
        $this->assertSame('external@example.test', $email->getTo()[0]->getAddress());
        $this->assertSame('Shipping '.$workorder->number, $email->getSubject());
        $this->assertSame("Owner: Current Owner\nAWB No.", $email->getTextBody());
    }

    public function test_scheduled_email_repeats_only_after_the_rule_interval(): void
    {
        config(['mail.default' => 'array', 'mail.from.address' => 'info@aviatechnik.ca']);
        $manual = $this->createManual();
        $event = \Mockery::mock(EventDefinition::class);
        $event->shouldReceive('key')->andReturn('manual.revision_check_due');
        $event->shouldReceive('dueSubjects')->andReturn(collect([$manual]));
        $event->shouldReceive('message')->with($manual)->andReturn(['text' => 'Revision check due']);
        $event->shouldReceive('repeatEveryMinutes')->andReturn(60);
        $rule = $this->createRule($event->key(), [
            ['type' => 'email', 'value' => 'hr@example.test'],
        ], ['repeat_policy' => 'minutes', 'repeat_every_minutes' => 10]);
        $runner = app(EventRunner::class);
        $delivery = app(NotificationEventEmailDelivery::class);
        $log = NotificationEventEmail::where('notification_event_rule_id', $rule->id)
            ->where('subject_id', $manual->id);

        $runner->run([$event]);
        $runner->run([$event]);
        $this->assertSame(1, $log->count());
        $this->assertSame(1, $delivery->sendDue());
        $runner->run([$event]);
        $this->assertSame(0, $delivery->sendDue());

        $this->travel(11)->minutes();
        $runner->run([$event]);
        $this->assertSame(1, $delivery->sendDue());
        $this->assertSame(1, $log->count());
        $this->travelBack();
    }

    public function test_birthday_events_deliver_once_per_birthday_year_in_both_channels(): void
    {
        Notification::fake();
        config(['mail.default' => 'array', 'mail.from.address' => 'info@aviatechnik.ca']);
        $birthday = $this->createUserWithRole('Technician', ['birthday' => '1990-01-01']);
        $recipient = $this->createUserWithRole('Manager');
        $advance = new BirthdayInTwoDaysEvent();
        $today = new BirthdayTodayEvent();
        $rules = [];
        foreach ([$advance, $today] as $event) {
            $rules[$event->key()] = $this->createRule($event->key(), [
                ['type' => 'user', 'value' => $recipient->id],
                ['type' => 'email', 'value' => 'hr@example.test'],
            ], ['repeat_policy' => 'minutes', 'repeat_every_minutes' => 10]);
        }
        $runner = app(EventRunner::class);
        $delivery = app(NotificationEventEmailDelivery::class);

        $this->travelTo(Carbon::parse('2025-12-30 06:00:00', config('app.timezone')));
        $advanceRule = $rules[$advance->key()];
        EventLog::query()->create([
            'event_key' => $advance->key(),
            'notification_event_rule_id' => $advanceRule->id,
            'subject_type' => get_class($birthday),
            'subject_id' => $birthday->id,
            'recipient_user_id' => $recipient->id,
            'first_sent_at' => now(),
            'last_sent_at' => now(),
            'sent_count' => 1,
        ]);
        $delivery->enqueue($advanceRule, $birthday, $advance->message($birthday), 0);
        $this->assertSame(1, $delivery->sendDue());

        $cases = [
            '2025-12-30' => [$advance, 0, 1, 0],
            '2026-01-01' => [$today, 1, 1, 1],
            '2026-12-30' => [$advance, 1, 2, 2],
            '2027-01-01' => [$today, 1, 2, 3],
        ];
        foreach ($cases as $date => [$event, $expectedNewEmails, $annualCount, $totalBellCount]) {
            $this->travelTo(Carbon::parse($date.' 06:00:00', config('app.timezone')));
            $runner->run([$event]);
            $runner->run([$event]);
            $this->assertSame($expectedNewEmails, $delivery->sendDue());
            $this->travel(11)->minutes();
            $runner->run([$event]);
            $this->assertSame(0, $delivery->sendDue());

            $rule = $rules[$event->key()];
            $this->assertSame($annualCount, NotificationEventEmail::query()
                ->where('notification_event_rule_id', $rule->id)
                ->where('subject_id', $birthday->id)
                ->whereNotNull('sent_at')
                ->count());
            $this->assertSame($annualCount, (int) EventLog::query()
                ->where('notification_event_rule_id', $rule->id)
                ->where('subject_id', $birthday->id)
                ->value('sent_count'));
            Notification::assertSentToTimes($recipient, NewMessageNotification::class, $totalBellCount);
        }
        $this->travelBack();
    }

    public function test_february_29_birthday_is_observed_on_february_28_in_non_leap_years(): void
    {
        $birthday = $this->createUserWithRole('Technician', ['birthday' => '1992-02-29']);
        $advance = new BirthdayInTwoDaysEvent();
        $today = new BirthdayTodayEvent();

        $this->travelTo(Carbon::parse('2027-02-26 06:00:00', config('app.timezone')));
        $this->assertTrue($advance->dueSubjects()->contains('id', $birthday->id));
        $this->assertSame(35, $advance->message($birthday)['ui']['birthday']['age']);

        $this->travelTo(Carbon::parse('2027-02-28 06:00:00', config('app.timezone')));
        $this->assertTrue($today->dueSubjects()->contains('id', $birthday->id));
        $this->assertSame(35, $today->message($birthday)['ui']['birthday']['age']);
        $this->assertFalse($advance->dueSubjects()->contains('id', $birthday->id));
        $this->travelBack();
    }

    public function test_email_is_deferred_on_transport_error_and_cancelled_on_disable(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $workorder = $this->createWorkorder(['user_id' => $admin->id]);
        $rule = $this->createRule('workorder.shipping_log_updated', [
            ['type' => 'email', 'value' => 'recipient@example.test'],
        ]);
        $delivery = app(NotificationEventEmailDelivery::class);
        $message = app(NotificationEventRuleResolver::class)->renderMessage($rule, ['text' => 'Shipping updated']);
        $delivery->enqueue($rule->load('recipients'), $workorder, $message);
        Mail::shouldReceive('raw')->once()->andThrow(new \RuntimeException('Unavailable'));
        $this->assertSame(0, $delivery->sendDue());
        $queued = NotificationEventEmail::where('notification_event_rule_id', $rule->id)->firstOrFail();
        $this->assertSame(1, (int) $queued->attempts);
        $this->assertNull($queued->sent_at);
        $this->assertSame(0, $delivery->sendDue());

        $this->actingAs($admin)->putJson(route('admin.notification-rules.update', $rule), [
            'event_key' => $rule->event_key,
            'enabled' => 0,
        ])->assertOk();
        $this->assertModelMissing($queued);
    }

    public function test_admin_can_create_notification_event_rule(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $manager = $this->createUserWithRole('Manager');

        $this->actingAs($admin)
            ->get(route('admin.notification-rules.index'))
            ->assertOk()
            ->assertSee('Notification Events');

        $response = $this->actingAs($admin)->post(route('admin.notification-rules.store'), [
            'event_key' => 'workorder.draft_created',
            'name' => 'Admin + Manager',
            'enabled' => 1,
            'respect_user_preferences' => 1,
            'exclude_actor' => 1,
            'recipient_roles' => [$admin->role_id, $manager->role_id],
        ]);

        $eventUrl = route('admin.notification-rules.index', ['event' => 'workorder.draft_created']);
        $response->assertRedirect($eventUrl);
        $response->assertSessionHasNoErrors();
        $this->get($eventUrl)->assertOk()
            ->assertSee('id="notificationEventCollapse'.md5('workorder.draft_created').'" class="accordion-collapse collapse show"', false);

        $rule = NotificationEventRule::query()->where('name', 'Admin + Manager')->firstOrFail();

        $this->assertTrue($rule->enabled);
        $this->assertSame('workorder.draft_created', $rule->event_key);
        $this->assertSame('info', $rule->severity);
        $this->assertSame('event_default', $rule->repeat_policy);
        $this->assertDatabaseHas('notification_event_rule_recipients', [
            'notification_event_rule_id' => $rule->id,
            'recipient_type' => 'role',
            'recipient_value' => (string) $admin->role_id,
        ]);
        $this->assertDatabaseHas('notification_event_rule_recipients', [
            'notification_event_rule_id' => $rule->id,
            'recipient_type' => 'role',
            'recipient_value' => (string) $manager->role_id,
        ]);
    }

    public function test_dynamic_recipient_checkbox_can_be_cleared(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $rule = NotificationEventRule::query()->create([
            'event_key' => 'tdr_process.overdue_start',
            'name' => 'TDR process overdue start',
            'enabled' => true,
            'severity' => 'danger',
            'repeat_policy' => 'event_default',
            'respect_user_preferences' => true,
            'exclude_actor' => true,
            'created_by' => $admin->id,
            'updated_by' => $admin->id,
        ]);
        $rule->recipients()->create([
            'recipient_type' => 'dynamic',
            'recipient_value' => 'system_admins',
        ]);

        $content = $this->actingAs($admin)
            ->get(route('admin.notification-rules.index'))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('name="recipient_dynamic[]"', $content);
        $this->assertStringContainsString('value="system_admins"', $content);
        $this->assertStringContainsString('type="checkbox"', $content);
        $this->assertStringNotContainsString('<select name="recipient_dynamic[]"', $content);

        $this->actingAs($admin)
            ->put(route('admin.notification-rules.update', $rule), [
                'event_key' => 'tdr_process.overdue_start',
                'name' => 'TDR process overdue start',
                'enabled' => 1,
                'respect_user_preferences' => 1,
                'exclude_actor' => 1,
            ])
            ->assertRedirect(route('admin.notification-rules.index', ['event' => 'tdr_process.overdue_start']))
            ->assertSessionHasNoErrors();

        $this->assertDatabaseMissing('notification_event_rule_recipients', [
            'notification_event_rule_id' => $rule->id,
            'recipient_type' => 'dynamic',
            'recipient_value' => 'system_admins',
        ]);
    }

    public function test_draft_workorder_created_rule_notifies_admin_and_manager_roles(): void
    {
        Notification::fake();

        $admin = $this->createUserWithRole('Admin');
        $manager = $this->createUserWithRole('Manager');
        $shipping = $this->createUserWithRole('Shipping');

        $workorder = $this->createWorkorder([
            'number' => 2,
            'user_id' => $shipping->id,
            'is_draft' => true,
        ]);

        $this->createRule('workorder.draft_created', [
            ['type' => 'role', 'value' => (string) $admin->role_id],
            ['type' => 'role', 'value' => (string) $manager->role_id],
        ], [
            'name' => 'Draft created recipients',
            'title_template' => 'New draft',
            'message_template' => 'Draft WO {workorder_no} created by {actor_name}. Unit: {part_number}.',
        ]);

        app(WorkorderNotifyService::class)->draftCreated($workorder, $shipping->id, $shipping->name);

        Notification::assertSentTo($admin, NewMessageNotification::class, function ($notification) use ($shipping, $workorder) {
            $data = $notification->toDatabase($shipping);

            return $data['event'] === 'draft_created'
                && $data['type'] === 'workorder'
                && $data['title'] === 'New draft'
                && $data['url'] === route('mains.show', $workorder->id)
                && str_contains($data['text'], 'Draft WO 2');
        });

        Notification::assertSentTo($manager, NewMessageNotification::class, function ($notification) use ($shipping) {
            $data = $notification->toDatabase($shipping);

            return str_contains($data['text'], $shipping->name);
        });
    }

    public function test_approved_workorder_uses_rules_only_and_notifies_technician_and_system_admin(): void
    {
        Notification::fake();

        $systemAdmin = $this->createUserWithRole('Admin', ['name' => 'System Admin']);
        $roleOnlyAdmin = $this->createUserWithRole('Admin', ['name' => 'Role Admin', 'is_admin' => false]);
        $technician = $this->createUserWithRole('Technician');
        $approver = $this->createUserWithRole('Manager');

        $workorder = $this->createWorkorder([
            'number' => 3001,
            'user_id' => $technician->id,
            'approve_at' => now(),
            'approve_name' => $approver->name,
        ]);

        $this->createRule('workorder.approved', [
            ['type' => 'dynamic', 'value' => 'workorder_technician'],
            ['type' => 'dynamic', 'value' => 'system_admins'],
        ], [
            'name' => 'Approved recipients',
            'severity' => 'success',
            'title_template' => 'Approved',
            'message_template' => 'Workorder {workorder_no} approved by {actor_name}.',
        ]);

        app(WorkorderNotifyService::class)->approved($workorder, $approver->id, $approver->name);

        Notification::assertSentTo($technician, NewMessageNotification::class);
        Notification::assertSentTo($systemAdmin, NewMessageNotification::class);
        Notification::assertNotSentTo($roleOnlyAdmin, NewMessageNotification::class);
    }

    public function test_registered_approved_event_without_rule_does_not_use_legacy_fallback(): void
    {
        Notification::fake();

        $systemAdmin = $this->createUserWithRole('Admin', ['name' => 'System Admin']);
        $technician = $this->createUserWithRole('Technician');
        $approver = $this->createUserWithRole('Manager');

        $workorder = $this->createWorkorder([
            'number' => 3002,
            'user_id' => $technician->id,
            'approve_at' => now(),
            'approve_name' => $approver->name,
        ]);

        app(WorkorderNotifyService::class)->approved($workorder, $approver->id, $approver->name);

        Notification::assertNothingSentTo($technician);
        Notification::assertNothingSentTo($systemAdmin);
    }

    public function test_unapproved_workorder_notifies_technician_and_system_admin(): void
    {
        Notification::fake();
        NotificationEventRule::query()->where('event_key', 'workorder.unapproved')->delete();

        $systemAdmin = $this->createUserWithRole('Admin', ['name' => 'System Admin']);
        $roleOnlyAdmin = $this->createUserWithRole('Admin', ['name' => 'Role Admin', 'is_admin' => false]);
        $technician = $this->createUserWithRole('Technician');
        $manager = $this->createUserWithRole('Manager');

        $workorder = $this->createWorkorder([
            'number' => 3003,
            'user_id' => $technician->id,
            'approve_at' => now(),
            'approve_name' => $manager->name,
        ]);

        $this->createRule('workorder.unapproved', [
            ['type' => 'dynamic', 'value' => 'workorder_technician'],
            ['type' => 'dynamic', 'value' => 'system_admins'],
        ], [
            'name' => 'Unapproved recipients',
            'severity' => 'warning',
            'title_template' => 'Unapproved',
            'message_template' => 'Workorder {workorder_no} unapproved by {actor_name}.',
        ]);

        app(WorkorderNotifyService::class)->unapproved($workorder, $manager->id, $manager->name);

        Notification::assertSentTo($technician, NewMessageNotification::class, function ($notification) use ($manager) {
            $data = $notification->toDatabase($manager);

            return $data['event'] === 'unapproved'
                && $data['severity'] === 'warning'
                && str_contains($data['text'], 'Workorder 3003 unapproved by ' . $manager->name);
        });
        Notification::assertSentTo($systemAdmin, NewMessageNotification::class);
        Notification::assertNotSentTo($roleOnlyAdmin, NewMessageNotification::class);
    }

    public function test_unapproved_workorder_observer_fires_when_approval_is_removed(): void
    {
        Notification::fake();
        NotificationEventRule::query()->where('event_key', 'workorder.unapproved')->delete();

        $technician = $this->createUserWithRole('Technician');
        $manager = $this->createUserWithRole('Manager');

        $workorder = $this->createWorkorder([
            'number' => 3004,
            'user_id' => $technician->id,
            'approve_at' => now(),
            'approve_name' => 'Previous Approver',
        ]);

        $this->createRule('workorder.unapproved', [
            ['type' => 'dynamic', 'value' => 'workorder_technician'],
        ], [
            'name' => 'Unapproved observer recipients',
            'severity' => 'warning',
            'title_template' => 'Unapproved',
            'message_template' => 'Workorder {workorder_no} unapproved by {actor_name}.',
        ]);

        $this->actingAs($manager);
        $workorder->approve_at = null;
        $workorder->approve_name = null;
        $workorder->save();

        Notification::assertSentTo($technician, NewMessageNotification::class, function ($notification) use ($manager) {
            $data = $notification->toDatabase($manager);

            return $data['event'] === 'unapproved'
                && str_contains($data['text'], 'Workorder 3004 unapproved by ' . $manager->name);
        });
    }

    public function test_assigned_workorder_rule_notifies_assigned_user_and_admin_role(): void
    {
        Notification::fake();

        $assignedUser = $this->createUserWithRole('Technician');
        $admin = $this->createUserWithRole('Admin', ['is_admin' => false]);
        $manager = $this->createUserWithRole('Manager');

        $workorder = $this->createWorkorder([
            'number' => 3201,
            'user_id' => $assignedUser->id,
        ]);

        $this->createRule('workorder.assigned', [
            ['type' => 'dynamic', 'value' => 'assigned_user'],
            ['type' => 'role', 'value' => (string) $admin->role_id],
        ], [
            'name' => 'Assigned recipients',
            'title_template' => 'Workorder assigned',
            'message_template' => 'Workorder {workorder_no} was assigned to you by {actor_name}.',
        ]);

        app(WorkorderNotifyService::class)->assigned($workorder, $manager->id, $manager->name);

        Notification::assertSentTo($assignedUser, NewMessageNotification::class);
        Notification::assertSentTo($admin, NewMessageNotification::class);
    }

    public function test_overdue_event_uses_rules_only_and_notifies_assigned_notify_user_and_system_admin(): void
    {
        Notification::fake();

        $systemAdmin = $this->createUserWithRole('Admin', ['name' => 'System Admin']);
        $roleOnlyAdmin = $this->createUserWithRole('Admin', ['name' => 'Role Admin', 'is_admin' => false]);
        $assignedUser = $this->createUserWithRole('Technician');
        $notifyUser = $this->createUserWithRole('Manager');
        $workorderOwner = $this->createUserWithRole('Shipping');

        $workorder = $this->createWorkorder([
            'number' => 4001,
            'user_id' => $workorderOwner->id,
        ]);

        $component = Component::query()->create([
            'manual_id' => $this->createManual()->id,
            'part_number' => 'PN-4001',
            'assy_part_number' => 'APN-4001',
            'name' => 'Test Component',
            'ipl_num' => 'IPL-4001',
            'assy_ipl_num' => 'AIPL-4001',
            'eff_code' => 'ALL',
            'units_assy' => 1,
            'log_card' => false,
            'repair' => false,
            'is_bush' => false,
        ]);

        $tdr = Tdr::query()->create([
            'workorder_id' => $workorder->id,
            'component_id' => $component->id,
            'serial_number' => 'SER-4001',
            'qty' => 1,
        ]);

        $processName = ProcessName::query()->create([
            'name' => 'Inspect',
            'process_sheet_name' => 'Inspect Sheet',
            'form_number' => 'FORM-4001',
            'std_days' => 1,
            'notify_user_id' => $notifyUser->id,
            'print_form' => false,
            'show_in_process_picker' => true,
        ]);

        TdrProcess::query()->create([
            'tdrs_id' => $tdr->id,
            'process_names_id' => $processName->id,
            'date_start' => now()->subDays(3)->toDateString(),
            'user_id' => $assignedUser->id,
        ]);

        $this->createRule('tdr_process.overdue_start', [
            ['type' => 'dynamic', 'value' => 'tdr_process_user'],
            ['type' => 'dynamic', 'value' => 'process_notify_user'],
            ['type' => 'dynamic', 'value' => 'system_admins'],
        ], [
            'name' => 'Overdue recipients',
            'severity' => 'danger',
            'title_template' => 'Process overdue',
            'message_template' => 'WO {workorder_no}: {process_name} overdue.',
            'exclude_actor' => false,
        ]);

        app(EventRunner::class)->run([new TdrProcessOverdueStartEvent()]);

        Notification::assertSentTo($assignedUser, NewMessageNotification::class);
        Notification::assertSentTo($notifyUser, NewMessageNotification::class);
        Notification::assertSentTo($systemAdmin, NewMessageNotification::class);
        Notification::assertNotSentTo($roleOnlyAdmin, NewMessageNotification::class);
    }

    public function test_birthday_in_two_days_rule_notifies_manager_and_system_admin(): void
    {
        Notification::fake();

        $manager = $this->createUserWithRole('Manager');
        $systemAdmin = $this->createUserWithRole('Admin', ['name' => 'System Admin']);
        $birthdayUser = $this->createUserWithRole('Technician', [
            'birthday' => now()->addDays(2)->toDateString(),
        ]);

        $this->createRule('user.birthday_2days', [
            ['type' => 'role', 'value' => (string) $manager->role_id],
            ['type' => 'dynamic', 'value' => 'system_admins'],
        ], [
            'name' => 'Birthday in two days',
            'title_template' => 'Birthday in 2 days',
            'message_template' => '{birthday_user_name} has a birthday in 2 days.',
            'exclude_actor' => false,
        ]);

        app(EventRunner::class)->run([new BirthdayInTwoDaysEvent()]);

        Notification::assertSentTo($manager, NewMessageNotification::class);
        Notification::assertSentTo($systemAdmin, NewMessageNotification::class);
        Notification::assertNotSentTo($birthdayUser, NewMessageNotification::class);
    }

    public function test_birthday_today_rule_can_notify_all_users(): void
    {
        Notification::fake();

        $birthdayUser = $this->createUserWithRole('Technician', [
            'birthday' => now()->toDateString(),
        ]);
        $manager = $this->createUserWithRole('Manager');
        $admin = $this->createUserWithRole('Admin', ['is_admin' => false]);

        $this->createRule('user.birthday_today', [
            ['type' => 'dynamic', 'value' => 'all_users'],
        ], [
            'name' => 'Birthday today',
            'title_template' => 'Birthday today',
            'message_template' => 'Today is {birthday_user_name} birthday.',
            'exclude_actor' => false,
        ]);

        app(EventRunner::class)->run([new BirthdayTodayEvent()]);

        Notification::assertSentTo($birthdayUser, NewMessageNotification::class);
        Notification::assertSentTo($manager, NewMessageNotification::class);
        Notification::assertSentTo($admin, NewMessageNotification::class);
    }

    public function test_notification_rule_update_is_logged_in_activity_log(): void
    {
        $admin = $this->createUserWithRole('Admin', ['is_admin' => false]);
        $manager = $this->createUserWithRole('Manager');

        $rule = $this->createRule('workorder.draft_created', [
            ['type' => 'role', 'value' => (string) $admin->role_id],
        ], [
            'name' => 'Draft recipients',
            'enabled' => true,
        ]);

        $this->actingAs($admin)->put(route('admin.notification-rules.update', $rule), [
            'event_key' => 'workorder.draft_created',
            'name' => 'Draft recipients',
            'enabled' => 0,
            'respect_user_preferences' => 1,
            'exclude_actor' => 1,
            'recipient_roles' => [$admin->role_id, $manager->role_id],
        ])->assertRedirect(route('admin.notification-rules.index', ['event' => 'workorder.draft_created']));

        $activity = Activity::query()
            ->where('log_name', 'notification_rules')
            ->where('event', 'updated')
            ->latest('id')
            ->first();

        $this->assertNotNull($activity);
        $this->assertSame('notification_rule_updated', $activity->description);
        $this->assertSame($admin->id, (int) $activity->causer_id);
        $this->assertSame($rule->id, (int) $activity->subject_id);
        $this->assertSame(false, data_get($activity->properties->toArray(), 'after.enabled'));
    }

    public function test_parts_process_cannot_start_until_previous_process_is_returned(): void
    {
        $manager = $this->createUserWithRole('Manager');
        $workorder = $this->createWorkorder();
        $component = Component::query()->create([
            'manual_id' => $workorder->unit->manual_id,
            'part_number' => 'SEQ-' . uniqid(),
            'name' => 'Sequence Component',
            'ipl_num' => '1-1',
            'eff_code' => 'ALL',
        ]);
        $tdr = Tdr::query()->create([
            'workorder_id' => $workorder->id,
            'component_id' => $component->id,
            'serial_number' => 'SEQ',
            'qty' => 1,
        ]);
        $firstName = $this->createProcessName('Sequence First');
        $secondName = $this->createProcessName('Sequence Second');

        TdrProcess::query()->create([
            'tdrs_id' => $tdr->id,
            'process_names_id' => $firstName->id,
            'sort_order' => 1,
            'date_start' => '2026-05-01',
        ]);
        $second = TdrProcess::query()->create([
            'tdrs_id' => $tdr->id,
            'process_names_id' => $secondName->id,
            'sort_order' => 2,
        ]);

        $this->actingAs($manager)
            ->patchJson(route('tdrprocesses.updateDate', $second), [
                'date_start' => '2026-05-02',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('date_start');
    }

    public function test_parts_process_locks_previous_dates_after_next_process_started(): void
    {
        $manager = $this->createUserWithRole('Manager');
        $workorder = $this->createWorkorder();
        $component = Component::query()->create([
            'manual_id' => $workorder->unit->manual_id,
            'part_number' => 'LOCK-' . uniqid(),
            'name' => 'Lock Component',
            'ipl_num' => '2-1',
            'eff_code' => 'ALL',
        ]);
        $tdr = Tdr::query()->create([
            'workorder_id' => $workorder->id,
            'component_id' => $component->id,
            'serial_number' => 'LOCK',
            'qty' => 1,
        ]);
        $firstName = $this->createProcessName('Lock First');
        $secondName = $this->createProcessName('Lock Second');

        $first = TdrProcess::query()->create([
            'tdrs_id' => $tdr->id,
            'process_names_id' => $firstName->id,
            'sort_order' => 1,
            'date_start' => '2026-05-01',
            'date_finish' => '2026-05-02',
        ]);
        TdrProcess::query()->create([
            'tdrs_id' => $tdr->id,
            'process_names_id' => $secondName->id,
            'sort_order' => 2,
            'date_start' => '2026-05-03',
        ]);

        $this->actingAs($manager)
            ->patchJson(route('tdrprocesses.updateDate', $first), [
                'date_finish' => '2026-05-04',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('date_start');
    }

    public function test_parts_process_allows_backfilling_gap_when_later_process_already_has_dates(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $workorder = $this->createWorkorder();
        $component = Component::query()->create([
            'manual_id' => $workorder->unit->manual_id,
            'part_number' => 'GAP-' . uniqid(),
            'name' => 'Gap Component',
            'ipl_num' => '2-2',
            'eff_code' => 'ALL',
        ]);
        $tdr = Tdr::query()->create([
            'workorder_id' => $workorder->id,
            'component_id' => $component->id,
            'serial_number' => 'GAP',
            'qty' => 1,
        ]);
        $firstName = $this->createProcessName('Gap First');
        $secondName = $this->createProcessName('Gap Second');
        $thirdName = $this->createProcessName('Gap Third');

        TdrProcess::query()->create([
            'tdrs_id' => $tdr->id,
            'process_names_id' => $firstName->id,
            'sort_order' => 1,
            'date_start' => '2026-05-01',
            'date_finish' => '2026-05-02',
        ]);
        $second = TdrProcess::query()->create([
            'tdrs_id' => $tdr->id,
            'process_names_id' => $secondName->id,
            'sort_order' => 2,
        ]);
        TdrProcess::query()->create([
            'tdrs_id' => $tdr->id,
            'process_names_id' => $thirdName->id,
            'sort_order' => 3,
            'date_start' => '2026-05-05',
        ]);

        $this->actingAs($admin)
            ->patchJson(route('tdrprocesses.updateDate', $second), [
                'date_start' => '2026-05-03',
            ])
            ->assertOk();

        $this->actingAs($admin)
            ->patchJson(route('tdrprocesses.updateDate', $second->fresh()), [
                'date_finish' => '2026-05-04',
            ])
            ->assertOk();
    }

    public function test_parts_process_rejects_dates_outside_sequence_order(): void
    {
        $manager = $this->createUserWithRole('Manager');
        $workorder = $this->createWorkorder();
        $component = Component::query()->create([
            'manual_id' => $workorder->unit->manual_id,
            'part_number' => 'SEQ-' . uniqid(),
            'name' => 'Sequence Component',
            'ipl_num' => '3-1',
            'eff_code' => 'ALL',
        ]);
        $tdr = Tdr::query()->create([
            'workorder_id' => $workorder->id,
            'component_id' => $component->id,
            'serial_number' => 'SEQ',
            'qty' => 1,
        ]);
        $firstName = $this->createProcessName('Sequence First');
        $secondName = $this->createProcessName('Sequence Second');
        $thirdName = $this->createProcessName('Sequence Third');

        TdrProcess::query()->create([
            'tdrs_id' => $tdr->id,
            'process_names_id' => $firstName->id,
            'sort_order' => 1,
            'date_start' => '2026-05-01',
            'date_finish' => '2026-05-02',
        ]);
        $second = TdrProcess::query()->create([
            'tdrs_id' => $tdr->id,
            'process_names_id' => $secondName->id,
            'sort_order' => 2,
            'date_start' => '2026-05-03',
        ]);
        TdrProcess::query()->create([
            'tdrs_id' => $tdr->id,
            'process_names_id' => $thirdName->id,
            'sort_order' => 3,
            'date_start' => '2026-05-05',
        ]);

        $this->actingAs($manager)
            ->patchJson(route('tdrprocesses.updateDate', $second), [
                'date_finish' => '2026-05-06',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('date_finish');

        $this->actingAs($manager)
            ->patchJson(route('tdrprocesses.updateDate', $second), [
                'date_start' => '2026-05-01',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('date_start');

        $this->actingAs($manager)
            ->patchJson(route('tdrprocesses.updateDate', $second), [
                'date_finish' => '2026-05-05',
            ])
            ->assertOk();
    }

    public function test_returning_process_notifies_that_next_process_is_ready(): void
    {
        Notification::fake();

        $admin = $this->createUserWithRole('Admin');
        $notifyUser = $this->createUserWithRole('Manager');
        $sentAuthor = $this->createUserWithRole('Technician');
        $workorder = $this->createWorkorder(['approve_at' => '2026-05-01']);
        $component = Component::query()->create([
            'manual_id' => $workorder->unit->manual_id,
            'part_number' => 'READY-' . uniqid(),
            'name' => 'Ready Component',
            'ipl_num' => '3-1',
            'eff_code' => 'ALL',
        ]);
        $tdr = Tdr::query()->create([
            'workorder_id' => $workorder->id,
            'component_id' => $component->id,
            'serial_number' => 'READY',
            'qty' => 1,
        ]);
        $firstName = $this->createProcessName('Ready First');
        $secondName = $this->createProcessName('Ready Second', ['notify_user_id' => $notifyUser->id]);

        $first = TdrProcess::query()->create([
            'tdrs_id' => $tdr->id,
            'process_names_id' => $firstName->id,
            'sort_order' => 1,
            'date_start' => '2026-05-01',
            'date_start_user_id' => $sentAuthor->id,
        ]);
        TdrProcess::query()->create([
            'tdrs_id' => $tdr->id,
            'process_names_id' => $secondName->id,
            'sort_order' => 2,
        ]);

        $this->createRule('tdr_process.ready_for_next', [
            ['type' => 'dynamic', 'value' => 'process_notify_user'],
            ['type' => 'dynamic', 'value' => 'previous_date_start_user'],
        ], [
            'name' => 'Next process ready',
            'title_template' => 'Next process ready',
            'message_template' => 'WO {workorder_no}: {process_name} after {previous_process_name}.',
            'exclude_actor' => false,
        ]);

        $this->actingAs($admin)
            ->patchJson(route('tdrprocesses.updateDate', $first), [
                'date_finish' => '2026-05-02',
            ])
            ->assertOk();

        Notification::assertSentTo($notifyUser, NewMessageNotification::class, function ($notification) use ($admin, $component) {
            $data = $notification->toDatabase($admin);

            return $data['event'] === 'process_ready_for_next'
                && $data['title'] === 'Next process ready'
                && str_contains($data['text'], 'Ready Second')
                && str_contains($data['text'], 'Ready First')
                && $data['payload']['part_number'] === $component->part_number
                && $data['payload']['serial_number'] === 'READY'
                && str_contains($data['payload']['detail_label'], $component->name);
        });

        Notification::assertSentTo($sentAuthor, NewMessageNotification::class, function ($notification) use ($sentAuthor) {
            $data = $notification->toDatabase($sentAuthor);

            return $data['event'] === 'process_ready_for_next'
                && $data['payload']['previous_date_start_user_id'] === $sentAuthor->id;
        });
    }

    public function test_ready_for_next_respects_mute_and_repeats_after_unmute_until_sent(): void
    {
        Notification::fake();

        $admin = $this->createUserWithRole('Admin');
        $recipient = $this->createUserWithRole('Technician');
        $workorder = $this->createWorkorder([
            'user_id' => $recipient->id,
            'approve_at' => '2026-05-01',
        ]);
        $recipient->update(['notification_prefs' => ['muted_workorders' => [$workorder->number]]]);
        $component = Component::query()->create([
            'manual_id' => $workorder->unit->manual_id,
            'part_number' => 'READY-' . uniqid(),
            'name' => 'Ready Repeat Component',
            'ipl_num' => '3-2',
            'eff_code' => 'ALL',
        ]);
        $tdr = Tdr::query()->create([
            'workorder_id' => $workorder->id,
            'component_id' => $component->id,
            'serial_number' => 'READY-REPEAT',
            'qty' => 1,
        ]);
        $firstName = $this->createProcessName('Ready Repeat First');
        $secondName = $this->createProcessName('Ready Repeat Second');

        $first = TdrProcess::query()->create([
            'tdrs_id' => $tdr->id,
            'process_names_id' => $firstName->id,
            'sort_order' => 1,
            'date_start' => '2026-05-01',
        ]);
        $second = TdrProcess::query()->create([
            'tdrs_id' => $tdr->id,
            'process_names_id' => $secondName->id,
            'sort_order' => 2,
        ]);

        $rule = $this->createRule('tdr_process.ready_for_next', [
            ['type' => 'dynamic', 'value' => 'workorder_technician'],
        ], [
            'name' => 'Next process ready repeat',
            'title_template' => 'Next process ready',
            'message_template' => 'WO {workorder_no}: send the detail to {process_name}.',
            'exclude_actor' => false,
        ]);

        \Carbon\Carbon::setTestNow('2026-05-11 06:00:00');
        $this->actingAs($admin)
            ->patchJson(route('tdrprocesses.updateDate', $first), [
                'date_finish' => '2026-05-02',
            ])
            ->assertOk();

        Notification::assertNothingSent();
        $this->assertDatabaseHas('event_logs', [
            'notification_event_rule_id' => $rule->id,
            'subject_type' => TdrProcess::class,
            'subject_id' => $second->id,
            'recipient_user_id' => $recipient->id,
            'last_sent_at' => null,
        ]);

        \Carbon\Carbon::setTestNow('2026-05-12 06:00:00');
        $runner = app(EventRunner::class);
        $event = new ProcessReadyForNextReminderEvent();
        $runner->run([$event]);
        Notification::assertNothingSent();

        $recipient->update(['notification_prefs' => ['mute_all' => true]]);
        $runner->run([$event]);
        Notification::assertNothingSent();

        $recipient->update(['notification_prefs' => []]);
        $runner->run([$event]);
        $runner->run([$event]);
        Notification::assertSentToTimes($recipient, NewMessageNotification::class, 1);
        \Carbon\Carbon::setTestNow('2026-05-13 06:00:00');
        $runner->run([$event]);
        Notification::assertSentToTimes($recipient, NewMessageNotification::class, 2);
        Notification::assertSentTo($recipient, NewMessageNotification::class, function ($notification) use ($recipient, $component) {
            $data = $notification->toDatabase($recipient);

            return $data['event'] === 'process_ready_for_next'
                && ($data['payload']['part_number'] ?? null) === $component->part_number
                && ($data['payload']['serial_number'] ?? null) === 'READY-REPEAT'
                && str_contains((string) ($data['payload']['detail_label'] ?? ''), $component->name);
        });

        $second->forceFill(['date_start' => '2026-05-13'])->save();
        \Carbon\Carbon::setTestNow('2026-05-14 06:00:00');
        $runner->run([$event]);

        Notification::assertSentToTimes($recipient, NewMessageNotification::class, 2);
        \Carbon\Carbon::setTestNow();
    }

    public function test_closed_workorders_skip_initial_and_repeated_process_notifications(): void
    {
        $recipient = $this->createUserWithRole('Technician');
        $rule = $this->createRule('tdr_process.ready_for_next', [
            ['type' => 'user', 'value' => $recipient->id],
        ], ['exclude_actor' => false]);
        $name = $this->createProcessName('STD Paint List');

        foreach ([TdrProcess::class, WorkorderStdProcess::class] as $processClass) {
            Notification::fake();
            $workorder = $this->createWorkorder([
                'user_id' => $recipient->id,
                'approve_at' => now()->subMonth(),
                'instruction_id' => $this->createOverhaulInstruction()->id,
                'scope_type' => Unit::SCOPE_FULL_UNIT,
            ]);
            $component = Component::create([
                'manual_id' => $workorder->unit->manual_id,
                'part_number' => uniqid('CLOSED-'),
                'name' => 'Closed WO part',
                'ipl_num' => '1-10',
                'eff_code' => 'ALL',
                'paint_list' => true,
            ]);
            $workorder->forceFill(['done_at' => now()->subWeek()->toDateString()])->save();
            if ($processClass === WorkorderStdProcess::class) {
                $process = WorkorderStdProcess::create([
                    'workorder_id' => $workorder->id, 'std_type' => 'paint',
                    'process_name_id' => $name->id, 'ignore_row' => false,
                ]);
            } else {
                $tdr = Tdr::create([
                    'workorder_id' => $workorder->id, 'component_id' => $component->id, 'qty' => 1,
                ]);
                $process = TdrProcess::create([
                    'tdrs_id' => $tdr->id, 'process_names_id' => $name->id,
                    'sort_order' => 1, 'ignore_row' => false,
                ]);
            }
            // Reproduce the stale reminder left behind when a WO is closed.
            $log = EventLog::create([
                'event_key' => 'tdr_process.ready_for_next',
                'notification_event_rule_id' => $rule->id,
                'subject_type' => $processClass, 'subject_id' => $process->id,
                'recipient_user_id' => $recipient->id,
                'first_sent_at' => now()->subMonth(), 'last_sent_at' => now()->subWeek(),
                'sent_count' => 10,
            ]);
            Notification::fake(); // Ignore assignment notifications from fixture creation.
            $this->assertNotNull($workorder->fresh()->done_at);
            app(\App\Services\ProcessSequenceNotifier::class)->notifyReady($process, $process);
            app(EventRunner::class)->run([new ProcessReadyForNextReminderEvent()]);
            Notification::assertNothingSent();
            $this->assertSame(10, (int) $log->fresh()->sent_count);

            $workorder->forceFill(['done_at' => null])->save();
            app(EventRunner::class)->run([new ProcessReadyForNextReminderEvent()]);
            Notification::assertSentToTimes($recipient, NewMessageNotification::class, 1);
            $this->assertSame(11, (int) $log->fresh()->sent_count);
        }
    }

    public function test_ready_for_next_reminder_skips_process_without_workorder(): void
    {
        Notification::fake();

        $recipient = $this->createUserWithRole('Technician');
        $component = Component::query()->create([
            'manual_id' => $this->createManual()->id,
            'part_number' => 'ORPHAN-' . uniqid(),
            'name' => 'Orphan Component',
            'ipl_num' => '9-9',
            'eff_code' => 'ALL',
        ]);
        $tdr = Tdr::query()->create([
            'workorder_id' => null,
            'component_id' => $component->id,
            'serial_number' => 'ORPHAN',
            'qty' => 1,
        ]);
        $processName = $this->createProcessName('Orphan Process');
        $process = TdrProcess::query()->create([
            'tdrs_id' => $tdr->id,
            'process_names_id' => $processName->id,
            'sort_order' => 1,
        ]);

        $rule = $this->createRule('tdr_process.ready_for_next', [
            ['type' => 'user', 'value' => $recipient->id],
        ], [
            'name' => 'Orphan ready reminder',
            'title_template' => 'Next process ready',
            'message_template' => 'WO {workorder_no}: send the detail to {process_name}.',
            'exclude_actor' => false,
        ]);

        EventLog::query()->create([
            'event_key' => 'tdr_process.ready_for_next',
            'notification_event_rule_id' => $rule->id,
            'subject_type' => TdrProcess::class,
            'subject_id' => $process->id,
            'recipient_user_id' => $recipient->id,
            'first_sent_at' => now()->subMinutes(2),
            'last_sent_at' => now()->subMinutes(2),
            'sent_count' => 1,
        ]);

        app(EventRunner::class)->run([new ProcessReadyForNextReminderEvent()]);

        Notification::assertNothingSent();
    }

    public function test_std_ready_for_next_uses_stress_ndt_cad_paint_order_for_notice_and_reminder(): void
    {
        Notification::fake();

        $manager = $this->createUserWithRole('Manager');
        $recipient = $this->createUserWithRole('Technician');
        $workorder = $this->createWorkorder([
            'user_id' => $recipient->id,
            'approve_at' => '2026-05-01',
            'instruction_id' => $this->createOverhaulInstruction()->id,
            'scope_type' => Unit::SCOPE_FULL_UNIT,
        ]);
        Component::create([
            'manual_id' => $workorder->unit->manual_id,
            'part_number' => uniqid('STD-'),
            'name' => 'STD sequence part',
            'ipl_num' => '1-10',
            'eff_code' => 'ALL',
            'stress_relief_list' => true,
            'ndt_list' => true,
            'cad_list' => true,
            'paint_list' => true,
        ]);
        $stressName = $this->createProcessName('STD Stress relief List');
        $ndtName = $this->createProcessName('STD NDT List');
        $cadName = $this->createProcessName('STD CAD List');
        $paintName = $this->createProcessName('STD Paint List');

        // Keep the legacy creation/id order deliberately wrong. Business
        // sequence must be based on std_type, never on database ids.
        $ndt = WorkorderStdProcess::query()->create([
            'workorder_id' => $workorder->id,
            'std_type' => 'ndt',
            'process_name_id' => $ndtName->id,
        ]);
        WorkorderStdProcess::query()->create([
            'workorder_id' => $workorder->id,
            'std_type' => 'cad',
            'process_name_id' => $cadName->id,
        ]);
        $stress = WorkorderStdProcess::query()->create([
            'workorder_id' => $workorder->id,
            'std_type' => 'stress',
            'process_name_id' => $stressName->id,
            'date_start' => '2026-05-02',
        ]);
        WorkorderStdProcess::query()->create([
            'workorder_id' => $workorder->id,
            'std_type' => 'paint',
            'process_name_id' => $paintName->id,
        ]);

        $this->createRule('tdr_process.ready_for_next', [
            ['type' => 'dynamic', 'value' => 'workorder_technician'],
        ], [
            'name' => 'STD next process order',
            'title_template' => 'Next process ready',
            'message_template' => 'WO {workorder_no}: {process_name} after {previous_process_name}.',
            'exclude_actor' => false,
        ]);

        \Carbon\Carbon::setTestNow('2026-05-03 08:00:00');
        $this->actingAs($manager)
            ->patchJson(route('workorder_std_processes.updateDate', $stress), [
                'date_finish' => '2026-05-03',
            ])
            ->assertOk();

        Notification::assertSentToTimes($recipient, NewMessageNotification::class, 1);
        Notification::assertSentTo($recipient, NewMessageNotification::class, function ($notification) use ($recipient, $stressName, $ndtName) {
            $data = $notification->toDatabase($recipient);

            return $data['event'] === 'process_ready_for_next'
                && ($data['payload']['process_name'] ?? null) === $ndtName->name
                && ($data['payload']['previous_process_name'] ?? null) === $stressName->name;
        });

        \Carbon\Carbon::setTestNow('2026-05-03 08:02:00');
        app(EventRunner::class)->run([new ProcessReadyForNextReminderEvent()]);

        Notification::assertSentToTimes($recipient, NewMessageNotification::class, 2);
        Notification::assertSentTo($recipient, NewMessageNotification::class, function ($notification) use ($recipient, $stressName, $ndtName, $ndt) {
            $data = $notification->toDatabase($recipient);

            return ($data['ui']['actor']['name'] ?? null) === 'System'
                && ($data['payload']['process_id'] ?? null) === $ndt->id
                && ($data['payload']['process_name'] ?? null) === $ndtName->name
                && ($data['payload']['previous_process_name'] ?? null) === $stressName->name;
        });
        \Carbon\Carbon::setTestNow();
    }

    public function test_ready_for_next_notification_and_reminder_skip_unapproved_workorder(): void
    {
        Notification::fake();

        $admin = $this->createUserWithRole('Admin');
        $recipient = $this->createUserWithRole('Technician');
        $workorder = $this->createWorkorder([
            'user_id' => $recipient->id,
            'approve_at' => null,
        ]);
        $component = Component::query()->create([
            'manual_id' => $workorder->unit->manual_id,
            'part_number' => 'UNAPPROVED-' . uniqid(),
            'name' => 'Unapproved Process Component',
            'ipl_num' => '9-8',
            'eff_code' => 'ALL',
        ]);
        $tdr = Tdr::query()->create([
            'workorder_id' => $workorder->id,
            'component_id' => $component->id,
            'serial_number' => 'UNAPPROVED',
            'qty' => 1,
        ]);
        $firstName = $this->createProcessName('Unapproved First');
        $secondName = $this->createProcessName('Unapproved Second');
        $first = TdrProcess::query()->create([
            'tdrs_id' => $tdr->id,
            'process_names_id' => $firstName->id,
            'sort_order' => 1,
            'date_start' => '2026-05-01',
        ]);
        $second = TdrProcess::query()->create([
            'tdrs_id' => $tdr->id,
            'process_names_id' => $secondName->id,
            'sort_order' => 2,
        ]);

        $rule = $this->createRule('tdr_process.ready_for_next', [
            ['type' => 'dynamic', 'value' => 'workorder_technician'],
        ], [
            'name' => 'Unapproved next process',
            'exclude_actor' => false,
        ]);

        $this->actingAs($admin)
            ->patchJson(route('tdrprocesses.updateDate', $first), [
                'date_finish' => '2026-05-02',
            ])
            ->assertOk();

        Notification::assertNothingSent();
        $this->assertDatabaseMissing('event_logs', [
            'event_key' => 'tdr_process.ready_for_next',
            'notification_event_rule_id' => $rule->id,
            'subject_type' => TdrProcess::class,
            'subject_id' => $second->id,
            'recipient_user_id' => $recipient->id,
        ]);

        EventLog::query()->create([
            'event_key' => 'tdr_process.ready_for_next',
            'notification_event_rule_id' => $rule->id,
            'subject_type' => TdrProcess::class,
            'subject_id' => $second->id,
            'recipient_user_id' => $recipient->id,
            'first_sent_at' => now()->subMinutes(2),
            'last_sent_at' => now()->subMinutes(2),
            'sent_count' => 1,
        ]);

        app(EventRunner::class)->run([new ProcessReadyForNextReminderEvent()]);

        Notification::assertNothingSent();

        $stressName = $this->createProcessName('Unapproved STD Stress');
        $ndtName = $this->createProcessName('Unapproved STD NDT');
        $stress = WorkorderStdProcess::query()->create([
            'workorder_id' => $workorder->id,
            'std_type' => 'stress',
            'process_name_id' => $stressName->id,
            'date_start' => '2026-05-01',
            'date_finish' => '2026-05-02',
        ]);
        $ndt = WorkorderStdProcess::query()->create([
            'workorder_id' => $workorder->id,
            'std_type' => 'ndt',
            'process_name_id' => $ndtName->id,
        ]);

        app(\App\Services\ProcessSequenceNotifier::class)->notifyReady($ndt, $stress);

        Notification::assertNothingSent();
        $this->assertDatabaseMissing('event_logs', [
            'event_key' => 'tdr_process.ready_for_next',
            'notification_event_rule_id' => $rule->id,
            'subject_type' => WorkorderStdProcess::class,
            'subject_id' => $ndt->id,
            'recipient_user_id' => $recipient->id,
        ]);
    }

    public function test_std_process_cannot_start_until_previous_std_process_is_returned(): void
    {
        $manager = $this->createUserWithRole('Manager');
        $workorder = $this->createWorkorder();
        $ndtName = $this->createProcessName('STD NDT List', ['show_in_process_picker' => false]);
        $cadName = $this->createProcessName('STD CAD List', ['show_in_process_picker' => false]);

        WorkorderStdProcess::query()->create([
            'workorder_id' => $workorder->id,
            'std_type' => 'ndt',
            'process_name_id' => $ndtName->id,
            'date_start' => '2026-05-01',
        ]);
        $cad = WorkorderStdProcess::query()->create([
            'workorder_id' => $workorder->id,
            'std_type' => 'cad',
            'process_name_id' => $cadName->id,
        ]);

        $this->actingAs($manager)
            ->patchJson(route('workorder_std_processes.updateDate', $cad), [
                'date_start' => '2026-05-02',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('date_start');
    }

    protected function createRule(string $eventKey, array $recipients, array $attributes = []): NotificationEventRule
    {
        $defaults = [
            'event_key' => $eventKey,
            'name' => 'Rule for ' . $eventKey,
            'enabled' => true,
            'severity' => 'info',
            'title_template' => 'Notification',
            'message_template' => 'Message',
            'repeat_policy' => 'event_default',
            'repeat_every_minutes' => null,
            'respect_user_preferences' => true,
            'exclude_actor' => true,
        ];

        $rule = NotificationEventRule::query()->create(array_merge($defaults, $attributes));

        foreach ($recipients as $recipient) {
            $rule->recipients()->create([
                'recipient_type' => $recipient['type'],
                'recipient_value' => $recipient['value'],
            ]);
        }

        return $rule;
    }

    protected function createProcessName(string $name, array $attributes = []): ProcessName
    {
        return ProcessName::query()->create(array_merge([
            'name' => $name . ' ' . uniqid(),
            'process_sheet_name' => 'QA',
            'form_number' => 'QA',
            'std_days' => 1,
            'print_form' => false,
            'show_in_process_picker' => true,
        ], $attributes));
    }
}
