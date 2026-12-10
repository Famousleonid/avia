<?php

namespace Tests\Feature;

use App\Models\Country;
use App\Models\CustomerAircraft;
use App\Models\CustomerContact;
use App\Models\CustomerInteractionNote;
use App\Models\CustomerMarketingProfile;
use App\Models\GeneralTask;
use App\Models\Main;
use App\Models\MarketingCompanyType;
use App\Models\MarketingSegment;
use App\Models\MarketingWoFile;
use App\Models\MarketingWoEstimateNotification;
use App\Models\MarketingWoEstimateOpenReminder;
use App\Models\ProjectSetting;
use App\Models\Task;
use App\Models\User;
use App\Models\UserFeatureAccess;
use App\Models\UserUiSetting;
use App\Models\WorkStage;
use App\Mail\MarketingWoEstimateDateMail;
use App\Mail\MarketingWoFileMail;
use App\Notifications\NewMessageNotification;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Notification;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Spatie\Activitylog\Models\Activity;
use Tests\BuildsDomainData;
use Tests\TestCase;

class MarketingTest extends TestCase
{
    use BuildsDomainData;
    use DatabaseTransactions;

    public function test_open_estimate_reminder_waits_ten_calendar_days_and_sends_once_per_order(): void
    {
        Mail::fake();
        $this->travelTo(Carbon::parse('2026-12-03 07:20', config('app.timezone')));
        ProjectSetting::query()->updateOrCreate(['key' => ProjectSetting::MARKETING_WO_ESTIMATE_OPEN_REMINDER], [
            'value' => ['emails' => ['sales@example.test', 'management@example.test']],
        ]);

        $due = $this->createWorkorder(['open_at' => '2026-11-23 23:59:59']);
        $prepared = [
            'open_at' => '2026-11-23 08:00:00',
            'wo_estimate_date' => '2026-11-25',
            'wo_estimate_amount' => '0',
        ];
        $unsent = $this->createWorkorder($prepared);
        $incomplete = $this->createWorkorder(['open_at' => $prepared['open_at']]);
        $incomplete->forceFill(['wo_estimate_sent_at' => '2026-11-26'])->save();
        $sent = $this->createWorkorder($prepared);
        $sent->forceFill(['wo_estimate_sent_at' => '2026-11-26'])->save();
        $this->createWorkorder(['open_at' => '2026-11-24 00:00:00']);
        $this->createWorkorder(['open_at' => $prepared['open_at'], 'is_draft' => true]);
        $this->createWorkorder(['open_at' => $prepared['open_at'], 'approve_at' => '2026-11-26']);
        $this->createWorkorder(['open_at' => $prepared['open_at']])->forceFill(['done_at' => '2026-11-26'])->save();

        $this->artisan('marketing:send-wo-estimate-open-reminders', ['--dry-run' => true])
            ->expectsOutput('Open WO estimate reminders due: 3.')->assertSuccessful();
        Mail::assertNothingSent();
        $this->assertSame(0, MarketingWoEstimateOpenReminder::query()->count());
        $this->artisan('marketing:send-wo-estimate-open-reminders')
            ->expectsOutput('Open WO estimate reminders sent: 3.')->assertSuccessful();
        $this->artisan('marketing:send-wo-estimate-open-reminders')
            ->expectsOutput('Open WO estimate reminders sent: 0.')->assertSuccessful();

        Mail::assertSent(MarketingWoEstimateDateMail::class, 6);
        foreach ([$due, $unsent, $incomplete] as $workorder) {
            $record = $workorder->estimateOpenReminder()->firstOrFail();
            $this->assertNotNull($record->sent_at);
            $this->assertSame(['sales@example.test', 'management@example.test'], $record->recipients);
            foreach ($record->recipients as $recipient) {
                Mail::assertSent(MarketingWoEstimateDateMail::class, fn ($mail) =>
                    $mail->notification->workorder_id === $workorder->id && $mail->hasTo($recipient));
            }
        }
    }

    public function test_sales_configures_and_previews_open_estimate_reminders_separately(): void
    {
        Mail::fake();
        $this->travelTo(Carbon::parse('2026-12-03 07:20', config('app.timezone')));
        $salesUser = $this->createUserWithRole('Manager');
        $this->grantMarketingAccess($salesUser);
        $this->actingAs($salesUser);
        ProjectSetting::setMarketingWoEstimateEmailSettings(['approval@example.test'], sendImmediately: false, repeatEveryDays: 5);
        $settingsUrl = route('marketing.settings.wo-estimate-email.update');
        $settings = [
            'event' => 'estimate_not_sent',
            'marketing_wo_estimate_email_recipients' => "Sales@example.test\nmanagement@example.test",
            'repeat_every_days' => 10,
            'subject_template' => 'Estimate due after {days} days',
            'body_template' => '| Opened | {open_date}',
        ];

        $this->get(route('marketing.index'))->assertOk()->assertSee('WO Estimate preparation or sending overdue');
        $this->patchJson($settingsUrl, array_replace($settings, ['repeat_every_days' => 0]))
            ->assertUnprocessable()->assertJsonValidationErrors('repeat_every_days');
        $this->patchJson($settingsUrl, $settings)->assertOk()->assertJsonPath('repeat_enabled', false);
        $this->assertSame(5, ProjectSetting::marketingWoEstimateEmailDelivery()['repeat_every_days']);
        $this->assertSame(['approval@example.test'], ProjectSetting::marketingWoEstimateEmailRecipients());
        $this->assertSame(['sales@example.test', 'management@example.test'], ProjectSetting::marketingWoEstimateOpenReminderSettings()['emails']);
        $preview = $this->postJson(route('marketing.settings.wo-estimate-email.preview'), $settings)->assertOk()
            ->assertJsonPath('subject', 'Estimate due after 10 days');
        $this->assertStringContainsString('23/Nov/2026', $preview->json('html'));

        $order = $this->createWorkorder();
        $editUrl = route('marketing.workorders.sales-fields.update', $order);
        $this->patchJson($editUrl, ['wo_estimate_sent_at' => '04/Dec/2026'])
            ->assertUnprocessable()->assertJsonValidationErrors('wo_estimate_sent_at');
        $this->patchJson($editUrl, ['wo_estimate_sent_at' => '02/Dec/2026'])->assertOk()
            ->assertJsonPath('workorder.estimate_sent_date.display', '02/Dec/2026');
        $this->patchJson($editUrl, ['wo_terms' => 'NET 30'])->assertOk();
        $this->assertSame('2026-12-02', $order->fresh()->wo_estimate_sent_at->toDateString());
        $this->patchJson($editUrl, ['wo_estimate_sent_at' => null])->assertOk();
        $this->assertNull($order->fresh()->wo_estimate_sent_at);
        Mail::assertNothingSent();
    }

    public function test_open_estimate_reminder_retries_only_the_failed_address(): void
    {
        $this->travelTo(Carbon::parse('2026-12-03 07:20', config('app.timezone')));
        $order = $this->createWorkorder(['open_at' => '2026-11-23']);
        ProjectSetting::query()->updateOrCreate(['key' => ProjectSetting::MARKETING_WO_ESTIMATE_OPEN_REMINDER], [
            'value' => ['emails' => ['sales@example.test', 'management@example.test']],
        ]);

        $success = \Mockery::mock(\Illuminate\Mail\PendingMail::class);
        $success->shouldReceive('send')->twice()->with(\Mockery::type(MarketingWoEstimateDateMail::class));
        $failure = \Mockery::mock(\Illuminate\Mail\PendingMail::class);
        $failure->shouldReceive('send')->once()->andThrow(new \RuntimeException('Transport unavailable'));
        Mail::shouldReceive('to')->once()->with('sales@example.test')->andReturn($success);
        Mail::shouldReceive('to')->twice()->with('management@example.test')->andReturn($failure, $success);

        $this->artisan('marketing:send-wo-estimate-open-reminders')->assertSuccessful();
        $reminder = $order->estimateOpenReminder()->firstOrFail();
        $this->assertNull($reminder->sent_at);
        $this->assertSame(['sales@example.test'], $reminder->recipients);
        $this->assertSame('Transport unavailable', $reminder->mail_error);

        $this->artisan('marketing:send-wo-estimate-open-reminders')->assertSuccessful();
        $this->assertNotNull($reminder->refresh()->sent_at);
        $this->assertNull($reminder->mail_error);
        $this->assertSame(['sales@example.test', 'management@example.test'], $reminder->recipients);
    }

    public function test_marketing_access_is_limited_to_assigned_users(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $manager = $this->createUserWithRole('Manager');
        $technician = $this->createUserWithRole('Technician');

        $this->grantMarketingAccess($admin);
        $this->grantMarketingAccess($manager);

        $this->actingAs($admin)
            ->get(route('marketing.index'))
            ->assertOk();

        $this->flushSession();
        $this->actingAs($manager)
            ->getJson(route('marketing.customers.index'))
            ->assertOk();

        $this->flushSession();
        $this->actingAs($technician)
            ->get(route('marketing.index'))
            ->assertForbidden();

        $this->actingAs($technician)
            ->getJson(route('marketing.customers.index'))
            ->assertForbidden();
    }

    public function test_sales_estimate_email_settings_use_existing_data_and_require_sales_access(): void
    {
        $salesUser = $this->createUserWithRole('Manager');
        $otherUser = $this->createUserWithRole('Manager');
        $this->grantMarketingAccess($salesUser);
        ProjectSetting::query()->updateOrCreate(['key' => ProjectSetting::MARKETING_WO_ESTIMATE_EMAIL], [
            'value' => [
                'emails' => ['sales@example.test'],
                'delay_days' => 5,
                'subject_template' => 'WO Estimate Date entered: {workorder_no} / {customer_name}',
                'body_template' => "WO Estimate Date was entered for {workorder_no}.\n\n{workorder_details}",
            ],
        ]);
        $workorder = $this->createWorkorder(['wo_estimate_date' => '2026-07-01']);
        $reminder = MarketingWoEstimateNotification::query()->create([
            'workorder_id' => $workorder->id,
            'customer_id' => $workorder->customer_id,
            'estimate_date' => '2026-07-01',
            'triggered_at' => '2026-07-01 08:00:00',
            'due_at' => '2026-07-06 00:00:00',
        ]);
        $url = route('marketing.settings.wo-estimate-email.update');
        $data = [
            'marketing_wo_estimate_email_recipients' => "sales@example.test;\nManager@Example.Test SALES@example.test",
            'subject_template' => 'Estimate ready for {workorder_no}',
            'body_template' => "Hello {customer_name}\n\n| WO | {workorder_no}",
            'send_immediately' => false,
            'repeat_every_days' => 7,
            'repeat_enabled' => true,
        ];

        $this->actingAs($otherUser)->get(route('marketing.index'))->assertForbidden();
        $this->patchJson($url, $data)->assertForbidden();
        $this->assertSame(['sales@example.test'], ProjectSetting::marketingWoEstimateEmailRecipients());
        $this->assertSame('2026-07-06', $reminder->fresh()->due_at->toDateString());

        $this->flushSession();
        $this->actingAs($salesUser)->get(route('admin.project-settings.index'))->assertForbidden();
        $this->get(route('marketing.index'))->assertOk()
            ->assertSeeInOrder(['id="marketingCompanyInfoButton"', 'id="marketingEstimateEmailSettingsButton"', 'title="Event email notifications"', 'bi-envelope-exclamation'], false)
            ->assertSee('sales@example.test')
            ->assertViewHas('woEstimateEmailDelivery', [
                'send_immediately' => false,
                'repeat_every_days' => 5,
                'repeat_enabled' => false,
            ])
            ->assertSee('Repeat reminders')
            ->assertSee('Email template')
            ->assertSee(ProjectSetting::WO_ESTIMATE_EMAIL_SUBJECT)
            ->assertSee('| Customer | {customer_name}')
            ->assertSee('| Invoice Date | {invoice_date}')
            ->assertDontSee('{workorder_details}');

        $this->patchJson($url, array_replace($data, ['marketing_wo_estimate_email_recipients' => 'invalid']))
            ->assertUnprocessable()->assertJsonValidationErrors('marketing_wo_estimate_email_recipients');
        $this->patchJson($url, array_replace($data, ['subject_template' => "Estimate\nExtra header"]))
            ->assertUnprocessable()->assertJsonValidationErrors('subject_template');
        $this->patchJson($url, array_replace($data, ['repeat_every_days' => 366]))
            ->assertUnprocessable()->assertJsonValidationErrors('repeat_every_days');
        $this->assertSame(ProjectSetting::WO_ESTIMATE_EMAIL_SUBJECT, ProjectSetting::marketingWoEstimateEmailTemplates()['subject_template']);
        $this->assertSame('2026-07-06', $reminder->fresh()->due_at->toDateString());

        $this->patchJson($url, $data)->assertOk()
            ->assertJsonPath('marketing_wo_estimate_email_recipients', "sales@example.test\nmanager@example.test")
            ->assertJsonPath('subject_template', $data['subject_template'])
            ->assertJsonPath('body_template', $data['body_template'])
            ->assertJsonPath('send_immediately', false)
            ->assertJsonPath('repeat_every_days', 7)
            ->assertJsonPath('repeat_enabled', true);
        $this->get(route('marketing.index'))->assertOk()->assertSee($data['subject_template'])
            ->assertSee('WO Estimate email reminders');
        $this->assertSame(['sales@example.test', 'manager@example.test'], ProjectSetting::marketingWoEstimateEmailRecipients());
        $this->assertDatabaseHas('marketing_wo_estimate_notifications', [
            'id' => $reminder->id,
            'due_at' => '2026-07-06 00:00:00',
        ]);

        $repeat = MarketingWoEstimateNotification::query()->create([
            'workorder_id' => $workorder->id,
            'estimate_date' => '2026-07-01',
            'due_at' => '2026-07-13 00:00:00',
        ]);
        $this->patchJson($url, array_replace($data, ['repeat_enabled' => false]))->assertOk()
            ->assertJsonPath('repeat_enabled', false)
            ->assertJsonPath('repeat_every_days', 7);
        $this->assertDatabaseMissing('marketing_wo_estimate_notifications', ['id' => $repeat->id]);
        $this->assertSame('2026-07-06', $reminder->fresh()->due_at->toDateString());

        $this->patchJson($url, [
            'marketing_wo_estimate_email_recipients' => '',
            'subject_template' => '',
            'body_template' => '',
        ])->assertOk()->assertJsonPath('body_template', ProjectSetting::WO_ESTIMATE_EMAIL_BODY);
        $this->assertSame([], ProjectSetting::marketingWoEstimateEmailRecipients());
    }

    public function test_sales_can_preview_the_draft_estimate_email_without_saving_or_sending(): void
    {
        Mail::fake();
        $salesUser = $this->createUserWithRole('Manager');
        $otherUser = $this->createUserWithRole('Manager');
        $this->grantMarketingAccess($salesUser);
        ProjectSetting::setMarketingWoEstimateEmailSettings(['sales@example.test'], 'Saved subject', 'Saved body');
        $url = route('marketing.settings.wo-estimate-email.preview');
        $draft = [
            'subject_template' => 'Draft for {workorder_no} / {customer_name}',
            'body_template' => "Estimate {wo_estimate_amount} <draft>\n\n| Quoted amount | {wo_estimate_amount}\n| Progress | {status}\n| Internal note | Review\n\n[View the workorder]({workorder_url})",
        ];

        $this->actingAs($otherUser)->postJson($url, $draft)->assertForbidden();
        $this->flushSession();
        $this->actingAs($salesUser)->postJson($url, array_replace($draft, ['subject_template' => "Invalid\nsubject"]))
            ->assertUnprocessable()->assertJsonValidationErrors('subject_template');
        $html = $this->postJson($url, $draft)->assertOk()
            ->assertJsonPath('subject', 'Draft for W100001 / Example Customer')->json('html');

        $this->assertStringContainsString('Estimate $4,200.00 &lt;draft&gt;', $html);
        $this->assertStringContainsString('Quoted amount</th>', $html);
        $this->assertStringContainsString('Internal note</th>', $html);
        $this->assertStringContainsString('Review</td>', $html);
        $this->assertStringContainsString('Waiting Approval', $html);
        $this->assertStringContainsString('<a href="#workorder">View the workorder</a>', $html);
        $this->assertStringNotContainsString('Invoice Date', $html);
        $this->assertStringNotContainsString('{workorder_details}', $html);
        $defaultHtml = $this->postJson($url, [
            'subject_template' => '', 'body_template' => '', 'repeat_every_days' => 9,
        ])->assertOk()
            ->assertJsonPath('subject', 'WO Waiting Approval reminder after 9 days: W100001 / Example Customer')->json('html');
        $this->assertSame(15, substr_count($defaultHtml, '<th '));
        $this->assertStringContainsString('<a href="#customer">Open marketing customer</a>', $defaultHtml);
        $this->assertSame([
            'subject_template' => 'Saved subject',
            'body_template' => 'Saved body',
        ], ProjectSetting::marketingWoEstimateEmailTemplates());
        $this->assertDatabaseMissing('workorders', ['number' => 100001]);
        Mail::assertNothingSent();
    }

    public function test_only_sales_access_allows_changing_approval_and_both_tables_show_its_audit(): void
    {
        $manager = $this->createUserWithRole('Manager');
        $salesUser = $this->createUserWithRole('Technician');
        $this->grantMarketingAccess($salesUser);
        $workorder = $this->createWorkorder(['user_id' => $manager->id]);
        $approvalUrl = route('marketing.workorders.approval.update', $workorder);
        $rowsUrl = route('marketing.customers.workorders', $workorder->customer_id);
        $workordersUrl = route('workorders.index', ['fragment' => 1, 'q' => $workorder->number]);

        $this->actingAs($manager)->patchJson($approvalUrl, ['approve_date' => '2026-11-12'])->assertForbidden();
        $this->patchJson(route('marketing.workorders.sales-fields.update', $workorder), ['approve_date' => '2026-11-12'])->assertForbidden();
        $this->postJson('/workorders/'.$workorder->id.'/approve', ['approve_date' => '2026-11-12'])->assertNotFound();
        $this->assertNull($workorder->fresh()->approve_at);

        $this->flushSession();
        $this->actingAs($salesUser);
        $this->patchJson($approvalUrl, [])->assertUnprocessable()->assertJsonValidationErrors('approve_date');
        $this->patchJson($approvalUrl, ['approve_date' => '31/Feb/2026'])->assertUnprocessable();
        $this->travelTo(Carbon::parse('2026-11-26 11:35:00'));
        $setTooltip = '26/Nov/2026 · '.$salesUser->name;
        $this->patchJson($approvalUrl, ['approve_date' => '12/Nov/2026'])->assertOk()
            ->assertJsonPath('workorder.approval_date.iso', '2026-11-12')
            ->assertJsonPath('workorder.approval_tooltip', $setTooltip);
        $this->getJson($rowsUrl)->assertOk()->assertJsonPath('items.0.approval_tooltip', $setTooltip);

        $this->travel(5)->minutes();
        $this->patchJson($approvalUrl, ['approve_date' => '2026-11-12'])->assertOk()
            ->assertJsonPath('workorder.approval_tooltip', $setTooltip);

        $this->flushSession();
        $mainRow = $this->actingAs($manager)->getJson($workordersUrl)->assertOk()->json('html');
        $this->assertStringContainsString(e($setTooltip), $mainRow);
        $this->assertStringContainsString('data-approval-tooltip', $mainRow);
        $this->assertStringNotContainsString('approve-btn', $mainRow);
        $this->patchJson($approvalUrl, ['approve_date' => null])->assertForbidden();

        $this->grantMarketingAccess($manager);
        $clearedTooltip = '26/Nov/2026 · '.$manager->name;
        $this->patchJson($approvalUrl, ['approve_date' => null])->assertOk()
            ->assertJsonPath('workorder.approval_date.iso', null)
            ->assertJsonPath('workorder.approval_tooltip', $clearedTooltip);
        $this->getJson($rowsUrl)->assertOk()->assertJsonPath('items.0.approval_tooltip', $clearedTooltip);
        $this->assertStringContainsString(e($clearedTooltip), $this->getJson($workordersUrl)->assertOk()->json('html'));
        $this->assertNull($workorder->fresh()->approve_name);

        $this->travel(5)->minutes();
        $this->patchJson($approvalUrl, ['approve_date' => '2026-11-15'])->assertOk();
        $approvalLog = $workorder->activities()->where('event', 'updated')->orderBy('id')->get();
        $this->assertCount(3, $approvalLog);
        $this->assertEquals([$salesUser->id, $manager->id, $manager->id], $approvalLog->pluck('causer_id')->all());
        $this->assertSame(['2026-11-12', null, '2026-11-15'], $approvalLog->map(function (Activity $entry): ?string {
            $date = $entry->getExtraProperty('attributes.approve_at');

            return $date === null ? null : Carbon::parse($date)->toDateString();
        })->all());
        $this->assertSame(['11:35', '11:40', '11:45'], $approvalLog->map(fn (Activity $entry) => $entry->created_at->format('H:i'))->all());

        $this->assertSame([[null, '2026-11-12'], ['2026-11-12', null], [null, '2026-11-15']],
            $approvalLog->map(function (Activity $entry): array {
                $previous = $entry->properties['old'];
                $current = $entry->properties['attributes'];
                $this->assertArrayHasKey('approve_at', $previous);
                $this->assertArrayHasKey('approve_at', $current);

                return array_map(
                    fn (?string $date) => $date === null ? null : Carbon::parse($date)->toDateString(),
                    [$previous['approve_at'], $current['approve_at']],
                );
            })->all());

        $admin = $this->createUserWithRole('Admin');
        $this->flushSession();
        $logRows = $this->actingAs($admin)->getJson(route('workorders.logs-json', $workorder))->assertOk()->json();
        $approvalRows = collect($logRows)->filter(fn (array $row) => collect($row['changes'])->contains('field', 'approve_at'))
            ->values();
        $this->assertSame([$manager->selection_name, $manager->selection_name, $salesUser->selection_name], $approvalRows->pluck('causer_name')->all());
        $this->assertSame(['26-Nov-26 11:45', '26-Nov-26 11:40', '26-Nov-26 11:35'], $approvalRows->pluck('created_at')->all());
        $clearedDate = collect($approvalRows[1]['changes'])->firstWhere('field', 'approve_at');
        $this->assertSame('Approve date', $clearedDate['label']);
        $this->assertSame('2026-11-12', Carbon::parse($clearedDate['old'])->toDateString());
        $this->assertNull($clearedDate['new']);
        $this->travelBack();
    }

    public function test_sales_estimate_date_is_overdue_after_five_calendar_days_until_approval(): void
    {
        $seller = $this->createUserWithRole('Manager');
        $this->grantMarketingAccess($seller);
        $customer = $this->createCustomer();
        $this->travelTo(Carbon::parse('2026-12-03 00:01', config('app.timezone')));

        $orders = collect([
            'fifth_day' => ['wo_estimate_amount' => '100.00', 'wo_estimate_date' => '2026-11-28'],
            'fourth_day' => ['wo_estimate_amount' => '100.00', 'wo_estimate_date' => '2026-11-29'],
            'no_amount' => ['wo_estimate_amount' => null, 'wo_estimate_date' => '2026-11-27'],
            'zero_amount' => ['wo_estimate_amount' => '0.00', 'wo_estimate_date' => '2026-11-27'],
            'no_date' => ['wo_estimate_amount' => '100.00', 'wo_estimate_date' => null],
            'approved' => ['wo_estimate_amount' => '100.00', 'wo_estimate_date' => '2026-11-27', 'approve_at' => '2026-11-30'],
        ])->map(fn (array $fields) => $this->createWorkorder($fields + ['customer_id' => $customer->id, 'user_id' => $seller->id]));

        $this->actingAs($seller);
        $this->get(route('marketing.index', ['tab' => 'all_workorders']))->assertOk()
            ->assertViewHas('initialAllWorkorders', fn ($page) =>
                collect($page['items'])->firstWhere('id', $orders['fifth_day']->id)['estimate_date_overdue'] === true)
            ->assertSee('aria-label="Open Invoice Date calendar"', false);

        $rows = collect($this->getJson(route('marketing.customers.workorders', $customer))
            ->assertOk()->json('items'))->keyBy('id');
        foreach ($orders as $name => $order) {
            $this->assertSame(in_array($name, ['fifth_day', 'zero_amount'], true), $rows[$order->id]['estimate_date_overdue'], $name);
        }

        $url = route('marketing.workorders.approval.update', $orders['fifth_day']);
        $this->patchJson($url, ['approve_date' => '03/Dec/2026'])
            ->assertOk()->assertJsonPath('workorder.estimate_date_overdue', false);
        $this->patchJson($url, ['approve_date' => null])
            ->assertOk()->assertJsonPath('workorder.estimate_date_overdue', true);

        $this->patchJson(route('marketing.workorders.sales-fields.update', $orders['fifth_day']), ['wo_estimate_amount' => null])
            ->assertOk()->assertJsonPath('workorder.estimate_date_overdue', false);
        $this->travelBack();
    }

    public function test_approval_backfill_uses_only_audit_matching_the_stored_date(): void
    {
        $seller = $this->createUserWithRole('Manager');
        $this->actingAs($seller);
        $approved = $this->createWorkorder();
        $cleared = $this->createWorkorder();
        $stale = $this->createWorkorder();
        $this->travelTo(Carbon::parse('2026-11-25 12:10:00'));
        foreach ([$approved, $cleared, $stale] as $workorder) {
            $workorder->forceFill(['approve_at' => '2026-11-20', 'approve_name' => $seller->name])->save();
        }
        $this->travel(5)->minutes();
        $cleared->forceFill(['approve_at' => null, 'approve_name' => null])->save();
        $stale->newQuery()->whereKey($stale->id)->update(['approve_at' => '2026-11-22']);

        $migration = require database_path('migrations/2026_11_26_120100_backfill_workorder_approval_changes.php');
        $migration->up();

        $this->assertSame('25/Nov/2026 · '.$seller->name, $approved->fresh()->approvalTooltip());
        $this->assertSame('25/Nov/2026 · '.$seller->name, $cleared->fresh()->approvalTooltip());
        $this->assertNull($stale->fresh()->approval_changed_at);
        $this->assertSame('22/Nov/2026 · '.$seller->name, $stale->fresh()->approvalTooltip());
        $this->travelBack();
    }

    public function test_library_country_reference_can_be_managed_by_admin(): void
    {
        $admin = $this->createUserWithRole('Admin');

        $this->actingAs($admin)
            ->post(route('library.countries.store'), [
                'name' => 'Testland',
                'alpha2' => 'XZ',
                'sort_order' => 900,
                'active' => '1',
            ])
            ->assertRedirect(route('library.countries.index'));

        $country = Country::query()->where('alpha2', 'XZ')->firstOrFail();

        $this->actingAs($admin)
            ->get(route('library.countries.index', ['q' => 'Testland']))
            ->assertOk()
            ->assertSee('Testland');

        $this->actingAs($admin)
            ->put(route('library.countries.update', $country), [
                'name' => 'Testland Updated',
                'alpha2' => 'XZ',
                'sort_order' => 901,
            ])
            ->assertRedirect(route('library.countries.index'));

        $this->assertDatabaseHas('countries', [
            'id' => $country->id,
            'name' => 'Testland Updated',
            'active' => false,
        ]);

        $this->actingAs($admin)
            ->delete(route('library.countries.destroy', $country->fresh()))
            ->assertRedirect(route('library.countries.index'));

        $this->assertDatabaseMissing('countries', [
            'id' => $country->id,
        ]);
    }

    public function test_library_country_reference_requires_country_access(): void
    {
        $technician = $this->createUserWithRole('Technician');
        $countryUser = $this->createUserWithRole('Technician', ['name' => 'Country Library User']);
        $this->grantFeatureAccess($countryUser, 'library.countries');

        $this->actingAs($technician)
            ->get(route('library.countries.index'))
            ->assertForbidden();

        $this->flushSession();
        $this->actingAs($countryUser)
            ->get(route('library.countries.index'))
            ->assertOk()
            ->assertSee('Library')
            ->assertSee('Countries')
            ->assertDontSee('/library/units', false)
            ->assertDontSee('/library/type-of-business', false);
    }

    public function test_library_type_of_business_reference_can_be_managed_by_admin(): void
    {
        $admin = $this->createUserWithRole('Admin');

        $this->actingAs($admin)
            ->post(route('library.type-of-business.store'), [
                'name' => 'Test Business Type',
                'sort_order' => 902,
            ])
            ->assertRedirect(route('library.type-of-business.index'));

        $companyType = MarketingCompanyType::query()
            ->where('name', 'Test Business Type')
            ->firstOrFail();

        $this->actingAs($admin)
            ->get(route('library.type-of-business.index', ['q' => 'Test Business Type']))
            ->assertOk()
            ->assertSee('Test Business Type');

        $this->actingAs($admin)
            ->put(route('library.type-of-business.update', $companyType), [
                'name' => 'Test Business Type Updated',
                'sort_order' => 903,
            ])
            ->assertRedirect(route('library.type-of-business.index'));

        $this->assertDatabaseHas('marketing_company_types', [
            'id' => $companyType->id,
            'name' => 'Test Business Type Updated',
            'sort_order' => 903,
        ]);

        $customer = $this->createCustomer(['name' => 'Business Type Lock Customer']);
        CustomerMarketingProfile::query()->create([
            'customer_id' => $customer->id,
            'lifecycle_status' => CustomerMarketingProfile::STATUS_EXISTING,
            'company_type_id' => $companyType->id,
        ]);

        $this->actingAs($admin)
            ->delete(route('library.type-of-business.destroy', $companyType->fresh()))
            ->assertRedirect(route('library.type-of-business.index'));

        $this->assertDatabaseHas('marketing_company_types', [
            'id' => $companyType->id,
        ]);

        CustomerMarketingProfile::query()
            ->where('customer_id', $customer->id)
            ->delete();

        $this->actingAs($admin)
            ->delete(route('library.type-of-business.destroy', $companyType->fresh()))
            ->assertRedirect(route('library.type-of-business.index'));

        $this->assertDatabaseMissing('marketing_company_types', [
            'id' => $companyType->id,
        ]);
    }

    public function test_library_type_of_business_reference_requires_business_type_access(): void
    {
        $technician = $this->createUserWithRole('Technician');
        $businessTypeUser = $this->createUserWithRole('Technician', ['name' => 'Business Type Library User']);
        $this->grantFeatureAccess($businessTypeUser, 'library.type_of_business');

        $this->actingAs($technician)
            ->get(route('library.type-of-business.index'))
            ->assertForbidden();

        $this->flushSession();
        $this->actingAs($businessTypeUser)
            ->get(route('library.type-of-business.index'))
            ->assertOk()
            ->assertSee('Library')
            ->assertSee('Type of Business')
            ->assertDontSee('/library/units', false)
            ->assertDontSee('/library/countries', false);
    }

    public function test_marketing_customer_profile_can_be_updated_and_listed(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $this->grantMarketingAccess($admin);

        $customer = $this->createCustomer(['name' => 'SkyService']);
        $companyType = MarketingCompanyType::query()->firstOrCreate(['name' => 'MRO'], ['sort_order' => 10]);
        $segment = MarketingSegment::query()->firstOrCreate(['name' => 'Regional'], ['sort_order' => 10]);
        $canada = Country::query()->firstOrCreate(['alpha2' => 'CA'], ['name' => 'Canada', 'sort_order' => 10, 'active' => true]);
        $unitedStates = Country::query()->firstOrCreate(['alpha2' => 'US'], ['name' => 'United States', 'sort_order' => 20, 'active' => true]);
        $plane = $this->createPlane(['type' => 'CL601']);

        $this->actingAs($admin)
            ->get(route('marketing.index'))
            ->assertOk()
            ->assertSee('data-marketing-page', false)
            ->assertSee('id="marketingShell"', false)
            ->assertDontSee('id="marketingSplitter"', false)
            ->assertSee('id="marketingCustomerPicker"', false)
            ->assertSeeInOrder([
                'class="marketing-toolbar"',
                '<h1 class="marketing-title">Sales</h1>',
                'id="marketingWorkordersButton"',
                'id="marketingCompanyInfoButton"',
                'id="marketingCustomersButton"',
                'id="marketingEstimateEmailSettingsButton"',
                'id="marketingShell"',
                'id="marketingCustomerPicker"',
                'id="marketingTabOverview"',
                'id="marketingTabContacts"',
                'id="marketingTabNotes"',
                'id="marketingTabWorkorders"',
                'id="marketingTabSalesReport"',
                'id="marketingPaneWorkorders"',
                'id="marketingPaneAllWorkorders"',
                'id="marketingWorkordersCount"',
                'id="marketingWorkordersOnlyActive"',
                'id="marketingWorkordersCustomerFilter"',
                'id="marketingPaneCompanyInfo"',
                'Companies (<span id="marketingResultCount" class="text-info fw-normal">0</span>)',
                'aria-label="Add company"',
                'aria-label="Company filters"',
                'id="marketingSearch"',
                '>Company</th>',
                '>Status</th>',
                '>Country</th>',
                '>Type of Business</th>',
                '>Segment</th>',
                '>A/C Type</th>',
                '>Contacts</th>',
                '>WO</th>',
                '>Follow-up</th>',
                'id="marketingRows"',
            ], false)
            ->assertDontSee('id="marketingTabCompanyInfo"', false)
            ->assertDontSee('>Item No.<', false)
            ->assertSee('aria-label="Close Company Info"', false)
            ->assertSee('placeholder="Company, contact, country, city, A/C"', false)
            ->assertSee('aria-placeholder="$0.00"', false)
            ->assertSee('.marketing-page input::placeholder', false)
            ->assertSee('.select2-selection__placeholder', false)
            ->assertSee('data-marketing-sales-field="wo_estimate_amount"', false)
            ->assertSee('contenteditable="plaintext-only"', false)
            ->assertSee('id="marketingCountry"', false)
            ->assertSee('id="detailCountryId"', false)
            ->assertSee('id="detailCity"', false)
            ->assertSee('id="detailStateProvince"', false)
            ->assertSee('id="detailPostCode"', false)
            ->assertSee('id="detailStreetAddress"', false)
            ->assertSee('id="detailCompanyNotes"', false)
            ->assertSee('id="marketingAddressCategories"', false)
            ->assertDontSee('marketing-city-select', false)
            ->assertSee('marketing-city-input', false)
            ->assertSee('list="detailCityOptions"', false)
            ->assertSee('id="createCityOptions"', false)
            ->assertSee('placeholder="Type city"', false)
            ->assertSee('initMarketingCityInputs', false)
            ->assertSee('renderCitySuggestions', false)
            ->assertSee('data-address-category', false)
            ->assertSee('Company (Name)')
            ->assertSee('Post Code')
            ->assertSee('Street Address')
            ->assertSee('Company Notes')
            ->assertSee('class="table table-sm table-hover align-middle mb-0 dir-table dir-table--ellipsis marketing-table"', false)
            ->assertSee('id="marketingWorkordersScroll"', false)
            ->assertSee('id="marketingWorkordersSearch"', false)
            ->assertSee('data-workorder-filter="number"', false)
            ->assertSee('data-workorder-choice="stages"', false)
            ->assertSee('data-workorder-choice="task_ids"', false)
            ->assertSee('value="disassembly"', false)
            ->assertSee('Clear stage filter')
            ->assertSee('Clear task filter')
            ->assertSee('data-workorder-filter="estimate_date" placeholder="Date" maxlength="11" data-project-date', false)
            ->assertSee('data-workorder-filter="approval_date" placeholder="Date" maxlength="11" data-project-date', false)
            ->assertSee('data-workorder-filter="invoice_date" placeholder="Date" maxlength="11" data-project-date', false)
            ->assertSee('data-workorder-filter="ship_date" placeholder="Date" maxlength="11" data-project-date', false)
            ->assertDontSee('data-workorder-filter="files"', false)
            ->assertSee('.marketing-workorders-table.dir-table thead {', false)
            ->assertSee('table-layout: fixed;', false)
            ->assertSee('id="marketingApprovalEditor" class="marketing-approval-editor" role="dialog"', false)
            ->assertSee('currentWorkorderFilters', false)
            ->assertSee('reloadWorkordersForFilterChange', false)
            ->assertSee('role="tablist"', false)
            ->assertSee('aria-controls="marketingPaneWorkorders"', false)
            ->assertSee('aria-controls="marketingPaneSalesReport"', false)
            ->assertSee("const defaultTab = 'overview';", false)
            ->assertSee('salesReport: ', false)
            ->assertSee('aircraftSalesReport: ', false)
            ->assertSee('componentSalesReport: ', false)
            ->assertSee('id="marketingSalesReportRows"', false)
            ->assertSee('id="marketingSalesReportCompany"', false)
            ->assertSee('id="marketingSalesReportWarning" class="marketing-sales-report-warning"', false)
            ->assertSee('id="marketingSalesReportModeCustomer"', false)
            ->assertSee('id="marketingSalesReportModeAircraft"', false)
            ->assertSee('id="marketingSalesReportModeComponent"', false)
            ->assertSee('id="marketingSalesReportAircraft"', false)
            ->assertSee('id="marketingSalesReportComponent"', false)
            ->assertSee('data-sales-report-aircraft-col', false)
            ->assertSee('data-sales-report-customer-col', false)
            ->assertSee('class="marketing-sales-report-date"', false)
            ->assertDontSee('<th>Company Name</th>', false)
            ->assertDontSee('id="marketingSalesReportWarning" class="alert alert-warning', false)
            ->assertDontSee('is-company-only', false)
            ->assertSee('.marketing-detail-tabs::after', false)
            ->assertSee('height: 1px;', false)
            ->assertSee('border: 2px solid transparent;', false)
            ->assertSee('border-bottom: 0;', false)
            ->assertSee('class="table table-sm table-hover align-middle mb-0 dir-table dir-table--ellipsis marketing-workorders-table"', false)
            ->assertSee('id="marketingMediaModal"', false)
            ->assertSee('data-marketing-media-drag-handle', false)
            ->assertSee('is-window-open', false)
            ->assertSee('syncMarketingFilesWindowButton', false)
            ->assertSee('beginMarketingMediaDrag', false)
            ->assertSee('keepMarketingMediaDialogReachable', false)
            ->assertSee('class="text-info" id="marketingMediaWoNumber"', false)
            ->assertSee('id="marketingFileUploadForm"', false)
            ->assertSee('id="marketingFileNotifyForm"', false)
            ->assertSee('<option value="">Choose a category</option>', false)
            ->assertSee("marketingFileCategory.addEventListener('change'", false)
            ->assertSee("workspace.managerFiles.filter(file => file.category === category)", false)
            ->assertSee('const selectedCategory = marketingUploadCategory.value;', false)
            ->assertSee('marketingFileCategory.value = selectedCategory;', false)
            ->assertSee('No files in this category', false)
            ->assertSee('Choose a category to view files.', false)
            ->assertSee('id="marketingFilePreviewSize"', false)
            ->assertSee('Main photos', false)
            ->assertSee('Send email notification', false)
            ->assertDontSee('data-marketing-file-upload', false)
            ->assertDontSee('data-marketing-file-confirm', false)
            ->assertSee('data-fancybox="${previewGroup}-images"', false)
            ->assertSee('data-type="iframe"', false)
            ->assertSee('id="marketingFileDropzone"', false)
            ->assertSee('Drag &amp; drop files here, or click to choose', false)
            ->assertSee("marketingFileDropzone?.addEventListener('drop'", false)
            ->assertSee('stageMarketingFiles(event.dataTransfer.files)', false)
            ->assertSee('Choose no more than 10 files.', false)
            ->assertSee('the file is larger than 10 MB.', false)
            ->assertSee('The email includes a link to the file in AVIA.', false)
            ->assertDontSee('modal-xl modal-dialog-scrollable', false)
            ->assertSee('class="marketing-file-summary"', false)
            ->assertDontSee('name="version_of_id"', false)
            ->assertDontSee('js-marketing-file-version', false)
            ->assertDontSee('Upload new version', false)
            ->assertSee('js-marketing-files', false)
            ->assertDontSee('js-marketing-media', false)
            ->assertSee('id="marketingProfileForm" data-no-spinner', false)
            ->assertSee('type="hidden" name="estimate_date"', false)
            ->assertSee('aria-label="Open WO Estimate Date calendar"', false)
            ->assertSee('type="hidden" name="wo_estimate_sent_at"', false)
            ->assertSee('aria-label="Open WO Estimate Sent Date calendar"', false)
            ->assertSee('type="hidden" name="sales_invoice_date"', false)
            ->assertSee('type="hidden" name="shipping_shipment_at"', false)
            ->assertSee("workorderSalesForm.querySelectorAll('input[data-project-date]')", false)
            ->assertSee("input.addEventListener('change', queueWorkorderFilterChange);", false)
            ->assertDontSee("workorderSalesForm.querySelectorAll('input[type=\"date\"]')", false)
            ->assertDontSee('id="marketingContactForm"', false)
            ->assertSee('id="marketingNoteForm" class="marketing-section" data-no-spinner', false)
            ->assertSee('Subject Line', false)
            ->assertSee('name="subject"', false)
            ->assertSee('id="marketingCreateForm" data-no-spinner', false)
            ->assertSee('class="table table-sm table-hover align-middle mb-0 dir-table dir-table--ellipsis marketing-contacts-table"', false)
            ->assertSee('Email 2', false)
            ->assertSee('Office #', false)
            ->assertSee('Cell #', false)
            ->assertSee('Type of Contact', false)
            ->assertSee('data-contact-sort="type"', false)
            ->assertSee("const contactTypeOptions = ['WO Estimates', 'WO Estimates/ Invoices', 'Invoices', 'Other'];", false)
            ->assertSee('contactTypeRank(a.contact_type)', false)
            ->assertDontSee('Number(Boolean(b.is_primary)) - Number(Boolean(a.is_primary))', false)
            ->assertSee('data-contact-id="${contact.id}"', false)
            ->assertSee('data-contact-new="1"', false)
            ->assertSee('data-contact-new-toggle', false)
            ->assertSee('data-contact-copy="all"', false)
            ->assertSee('data-contact-copy="emails"', false)
            ->assertSee('data-contact-copy="phones"', false)
            ->assertSee('setContactFormEditing', false)
            ->assertSee('copyMarketingContacts', false)
            ->assertSee('setNewContactFormVisible', false)
            ->assertSee('marketing-contact-edit', false)
            ->assertSee('readonly>', false)
            ->assertSee("const filtersKey = 'filters';", false)
            ->assertSee("const selectedCustomerKey = 'selected_customer_id';", false)
            ->assertSee('restoreSelectedCustomerId', false)
            ->assertSee('saveSelectedCustomer(data.customer.id)', false)
            ->assertSee('change.marketingFilters', false)
            ->assertSee('marketing-filter-clear', false)
            ->assertSee('initFilterClearButtons', false)
            ->assertSee('initMarketingAircraftSelects', false)
            ->assertSee('html[data-bs-theme="dark"] .marketing-company-filters .marketing-filter .select2-container--default .select2-selection--single', false)
            ->assertSee('--marketing-control-sm-height: 31px;', false)
            ->assertSee('.marketing-field .form-control-sm', false)
            ->assertSee('id="marketingCustomerLoading" class="marketing-muted small" role="status" hidden', false)
            ->assertSee('marketing-workorder-complete', false)
            ->assertSee("wo.is_complete ? 'marketing-workorder-complete'", false)
            ->assertSee('marketing-workorder-stage work-stage-color', false)
            ->assertSee('marketing-files-cell-button js-marketing-files', false)
            ->assertSee('marketing-workorders-empty-content', false)
            ->assertDontSee('size="8"', false);

        $update = $this->actingAs($admin)->patchJson(route('marketing.customers.profile.update', $customer), [
            'name' => 'SkyService Ltd',
            'lifecycle_status' => CustomerMarketingProfile::STATUS_EXISTING,
            'country_id' => $canada->id,
            'city' => 'Toronto',
            'state_province' => 'Ontario',
            'post_code' => 'M5V 1A1',
            'street_address' => '123 Airport Road',
            'company_notes' => 'Send quotes to purchasing before calling.',
            'address_categories' => [
                [
                    'key' => 'logistics',
                    'country_id' => $canada->id,
                    'city' => 'Toronto',
                    'state_province' => 'Ontario',
                    'post_code' => 'M5V 1A1',
                    'street_address' => '123 Airport Road',
                ],
                [
                    'key' => 'shipping',
                    'country_id' => $unitedStates->id,
                    'city' => 'Miami',
                    'state_province' => 'Florida',
                    'post_code' => '33101',
                    'street_address' => '400 Aviation Way',
                ],
            ],
            'company_type_id' => $companyType->id,
            'segment_id' => $segment->id,
            'terms_label' => 'NET 30',
            'aircraft_ids' => [$plane->id],
        ]);

        $update->assertOk()
            ->assertJsonPath('customer.name', 'SkyService Ltd')
            ->assertJsonPath('customer.country', 'Canada')
            ->assertJsonPath('customer.profile.country_id', $canada->id)
            ->assertJsonPath('customer.profile.city', 'Toronto')
            ->assertJsonPath('customer.profile.state_province', 'Ontario')
            ->assertJsonPath('customer.profile.post_code', 'M5V 1A1')
            ->assertJsonPath('customer.profile.street_address', '123 Airport Road')
            ->assertJsonPath('customer.profile.company_notes', 'Send quotes to purchasing before calling.')
            ->assertJsonPath('customer.profile.formatted_address', "123 Airport Road\nToronto, Ontario M5V 1A1\nCanada")
            ->assertJsonPath('customer.profile.address_categories.0.label', 'Logistics')
            ->assertJsonPath('customer.profile.address_categories.1.label', 'Shipping')
            ->assertJsonPath('customer.profile.address_categories.1.city', 'Miami')
            ->assertJsonPath('customer.profile.address_categories.1.post_code', '33101')
            ->assertJsonPath('customer.profile.address_categories.1.address', "400 Aviation Way\nMiami, Florida 33101\nUnited States")
            ->assertJsonPath('customer.profile.address_categories.4.label', 'Purchasing')
            ->assertJsonPath('customer.aircraft.0.type', 'CL601');

        $this->assertDatabaseHas('customer_marketing_profiles', [
            'customer_id' => $customer->id,
            'country_id' => $canada->id,
            'country' => 'Canada',
            'city' => 'Toronto',
            'state_province' => 'Ontario',
            'post_code' => 'M5V 1A1',
            'street_address' => '123 Airport Road',
            'company_notes' => 'Send quotes to purchasing before calling.',
            'terms_label' => 'NET 30',
        ]);
        $this->assertDatabaseHas('customer_aircraft', [
            'customer_id' => $customer->id,
            'plane_id' => $plane->id,
        ]);

        $list = $this->actingAs($admin)->getJson(route('marketing.customers.index', [
            'q' => 'SkyService',
            'country_id' => $canada->id,
            'plane_id' => $plane->id,
        ]));

        $list->assertOk()
            ->assertJsonPath('items.0.name', 'SkyService Ltd')
            ->assertJsonPath('items.0.company_type', 'MRO');

        $cities = $this->actingAs($admin)->getJson(route('marketing.cities', [
            'country_id' => $canada->id,
            'q' => 'Tor',
        ]));

        $cities->assertOk()
            ->assertJsonPath('results.0.text', 'Toronto');

        $legacyCustomer = $this->createCustomer(['name' => 'Legacy Country Customer']);
        CustomerMarketingProfile::query()->create([
            'customer_id' => $legacyCustomer->id,
            'lifecycle_status' => CustomerMarketingProfile::STATUS_EXISTING,
            'country' => 'Canada',
        ]);

        $legacyList = $this->actingAs($admin)->getJson(route('marketing.customers.index', [
            'q' => 'Legacy Country',
            'country_id' => $canada->id,
        ]));

        $legacyList->assertOk()
            ->assertJsonPath('items.0.name', 'Legacy Country Customer')
            ->assertJsonPath('items.0.country', 'Canada');

        $created = $this->actingAs($admin)->postJson(route('marketing.customers.store'), [
            'name' => 'New Prospect Co',
            'lifecycle_status' => CustomerMarketingProfile::STATUS_POTENTIAL,
            'country_id' => $unitedStates->id,
            'city' => 'Miami',
            'state_province' => 'Florida',
            'post_code' => '33101',
            'street_address' => '400 Aviation Way',
            'company_notes' => 'Prefers email follow-up.',
            'company_type_id' => $companyType->id,
            'segment_id' => $segment->id,
            'aircraft_ids' => [$plane->id],
        ]);

        $created->assertCreated()
            ->assertJsonPath('customer.name', 'New Prospect Co')
            ->assertJsonPath('customer.directory_filter.has_profile', true)
            ->assertJsonPath('customer.profile.lifecycle_status', CustomerMarketingProfile::STATUS_POTENTIAL);

        $createdCustomerId = $created->json('customer.id');

        $this->assertDatabaseHas('customers', [
            'id' => $createdCustomerId,
            'name' => 'New Prospect Co',
        ]);
        $this->assertDatabaseHas('customer_marketing_profiles', [
            'customer_id' => $createdCustomerId,
            'lifecycle_status' => CustomerMarketingProfile::STATUS_POTENTIAL,
            'country_id' => $unitedStates->id,
            'country' => 'United States',
            'city' => 'Miami',
            'state_province' => 'Florida',
            'post_code' => '33101',
            'street_address' => '400 Aviation Way',
            'company_notes' => 'Prefers email follow-up.',
        ]);

        $withoutProfile = $this->createCustomer(['name' => 'Directory customer without profile']);
        CustomerContact::query()->create([
            'customer_id' => $customer->id,
            'first_name' => 'First',
            'is_primary' => true,
        ]);
        CustomerContact::query()->create([
            'customer_id' => $customer->id,
            'first_name' => 'Second',
            'email_2' => 'directory-secondary@example.test',
            'is_primary' => false,
        ]);

        $directory = $this->getJson(route('marketing.customers.index', ['directory' => 1, 'per_page' => 1]))
            ->assertOk()
            ->assertJsonMissingPath('pagination');
        $companies = collect($directory->json('items'))->keyBy('id');
        $this->assertContains('directory-secondary@example.test', $companies[$customer->id]['directory_filter']['search_terms']);
        $this->assertContains('CL601', $companies[$customer->id]['directory_filter']['search_terms']);
        $this->assertSame('Canada', $companies[$legacyCustomer->id]['directory_filter']['legacy_country']);
        $this->assertFalse($companies[$withoutProfile->id]['directory_filter']['has_profile']);

        $this->getJson(route('marketing.customers.index', ['q' => 'directory-secondary@example.test', 'per_page' => 1]))
            ->assertOk()
            ->assertJsonPath('items.0.id', $customer->id)
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonMissingPath('items.0.directory_filter');
    }

    public function test_marketing_customer_workorders_endpoint_filters_columns_and_global_search(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $this->grantMarketingAccess($admin);

        $customer = $this->createCustomer(['name' => 'WO Filter Customer']);
        $otherCustomer = $this->createCustomer(['name' => 'Other WO Customer']);
        CustomerMarketingProfile::query()->create([
            'customer_id' => $customer->id,
            'lifecycle_status' => CustomerMarketingProfile::STATUS_EXISTING,
            'terms_label' => 'NET 45',
        ]);

        $repair = $this->createInstruction(['name' => 'Repair']);
        $overhaul = $this->createInstruction(['name' => 'Overhaul']);
        $selectedUnit = $this->createUnit([
            'part_number' => 'PN-FILTER-100',
            'name' => 'Landing Gear Assembly',
            'description' => 'Main landing gear',
        ]);
        $otherUnit = $this->createUnit([
            'part_number' => 'PN-OTHER-200',
            'name' => 'Hydraulic Pump',
            'description' => 'Pump description',
        ]);

        $matching = $this->createWorkorder([
            'customer_id' => $customer->id,
            'unit_id' => $selectedUnit->id,
            'instruction_id' => $repair->id,
            'number' => 321001,
            'customer_po' => 'RO-FILTER-900',
            'serial_number' => 'SER-FILTER-001',
            'description' => 'Fallback description',
            'open_at' => '2026-05-01 08:00:00',
            'wo_terms' => 'NET 60',
            'wo_estimate_amount' => '12345.00',
            'wo_estimate_date' => '2026-05-01',
            'approve_at' => '2026-05-10 08:00:00',
        ]);

        $waiting = $this->createWorkorder([
            'customer_id' => $customer->id,
            'unit_id' => $otherUnit->id,
            'instruction_id' => $overhaul->id,
            'number' => 321002,
            'customer_po' => 'RO-OTHER-900 OVH Flow',
            'serial_number' => '00235',
            'description' => 'Other description',
            'open_at' => '2026-06-01 08:00:00',
            'wo_estimate_date' => '2026-04-30',
            'approve_at' => null,
        ]);

        $complete = $this->createWorkorder([
            'customer_id' => $customer->id,
            'unit_id' => $otherUnit->id,
            'instruction_id' => $repair->id,
            'number' => 321003,
            'customer_po' => 'RO-COMPLETE-900',
            'serial_number' => '00197',
            'description' => 'Complete description',
            'open_at' => '2026-07-01 08:00:00',
            'wo_estimate_date' => '2026-05-02',
            'approve_at' => '2026-07-02 08:00:00',
        ]);

        $complete->forceFill(['done_at' => '2026-07-05', 'done_user_id' => $admin->id])->save();

        WorkStage::where('workflow_key', 'ovh_in_process')->update(['name' => 'OVH Flow & Repair', 'text_color' => '#245678']);

        $this->createWorkorder([
            'customer_id' => $otherCustomer->id,
            'unit_id' => $selectedUnit->id,
            'instruction_id' => $repair->id,
            'number' => 321004,
            'serial_number' => 'SER-FILTER-OTHER-CUSTOMER',
        ]);

        $this->actingAs($admin)->getJson(route('marketing.customers.workorders', [
            'customer' => $customer,
            'wo_q' => 'SER-FILTER',
        ]))
            ->assertOk()
            ->assertJsonPath('items.0.number_label', 'W321001')
            ->assertJsonCount(1, 'items');

        $this->actingAs($admin)->getJson(route('marketing.customers.workorders', [
            'customer' => $customer,
            'wo_part' => 'PN-FILTER',
        ]))
            ->assertOk()
            ->assertJsonPath('items.0.id', $matching->id)
            ->assertJsonCount(1, 'items');

        $serialResponse = $this->actingAs($admin)->getJson(route('marketing.customers.workorders', [
            'customer' => $customer,
            'wo_serial' => '001',
        ]));

        $serialResponse->assertOk()
            ->assertJsonPath('items.0.id', $complete->id)
            ->assertJsonPath('items.0.serial_number', '00197')
            ->assertJsonCount(2, 'items');
        $this->assertStringNotContainsString('00235', $serialResponse->getContent());

        $stageFilter = ['customer' => $customer, 'wo_status' => 'oVh fLoW', 'per_page' => 1];
        $this->getJson(route('marketing.customers.workorders', $stageFilter))
            ->assertOk()
            ->assertJsonPath('items.0.id', $complete->id)
            ->assertJsonPath('items.0.status', 'OVH Flow & Repair')
            ->assertJsonPath('items.0.stage_color', '#245678')
            ->assertJsonPath('items.0.is_complete', true)
            ->assertJsonPath('pagination.total', 2)
            ->assertJsonPath('pagination.next_page', 2)
            ->assertJsonCount(1, 'items');

        $this->getJson(route('marketing.customers.workorders', $stageFilter + ['page' => 2]))
            ->assertOk()
            ->assertJsonPath('items.0.id', $matching->id)
            ->assertJsonPath('items.0.status', 'OVH Flow & Repair')
            ->assertJsonPath('items.0.is_complete', false);

        $this->getJson(route('marketing.customers.workorders', ['customer' => $customer, 'wo_q' => 'OVH Flow']))
            ->assertOk()
            ->assertJsonPath('items.1.id', $waiting->id)
            ->assertJsonPath('items.1.status', null)
            ->assertJsonPath('pagination.total', 3);

        $this->actingAs($admin)->getJson(route('marketing.customers.workorders', [
            'customer' => $customer,
            'wo_terms' => 'NET 60',
        ]))
            ->assertOk()
            ->assertJsonPath('items.0.id', $matching->id)
            ->assertJsonPath('items.0.terms', 'NET 60')
            ->assertJsonCount(1, 'items');

        $this->actingAs($admin)->getJson(route('marketing.customers.workorders', [
            'customer' => $customer,
            'wo_estimate' => '12345',
        ]))
            ->assertOk()
            ->assertJsonPath('items.0.id', $matching->id)
            ->assertJsonPath('items.0.estimate_amount.value', '12345.00')
            ->assertJsonPath('items.0.estimate_amount.display', '$12,345')
            ->assertJsonCount(1, 'items');

        $this->actingAs($admin)->getJson(route('marketing.customers.workorders', [
            'customer' => $customer,
            'wo_estimate_date' => '01/May/2026',
        ]))
            ->assertOk()
            ->assertJsonPath('items.0.id', $matching->id)
            ->assertJsonCount(1, 'items');

        $group = GeneralTask::create(['name' => 'Sales Stage fixtures', 'sort_order' => 10]);
        $quotation = Task::create(['name' => 'In Quotation', 'general_task_id' => $group->id]);
        Main::create([
            'workorder_id' => $waiting->id,
            'task_id' => $quotation->id,
            'general_task_id' => $group->id,
            'date_finish' => '2026-06-02',
        ]);

        $this->getJson(route('marketing.customers.workorders', [
            'customer' => $customer,
            'wo_status' => 'approval',
            'wo_q' => 'OVH Flow',
        ]))
            ->assertOk()
            ->assertJsonPath('items.0.id', $waiting->id)
            ->assertJsonPath('items.0.status', 'Wait Approval')
            ->assertJsonCount(1, 'items');

        $this->getJson(route('marketing.customers.workorders', ['customer' => $customer, 'wo_status' => 'Waiting Approval']))
            ->assertOk()->assertJsonPath('pagination.total', 0);

        $choices = [
            'customer' => $customer,
            'wo_stages' => 'ovh_in_process,wait_approval',
            'wo_task_ids' => $repair->id.','.$overhaul->id,
            'per_page' => 1,
        ];
        $this->getJson(route('marketing.customers.workorders', $choices + ['page' => 2]))
            ->assertOk()
            ->assertJsonPath('pagination.total', 3)
            ->assertJsonPath('items.0.id', $waiting->id)
            ->assertJsonPath('items.0.status', 'Wait Approval')
            ->assertJsonPath('items.0.task', 'Overhaul');

        $this->getJson(route('marketing.customers.workorders', array_replace($choices, [
            'wo_task_ids' => (string) $repair->id,
            'wo_approval_date' => '10/May/2026',
        ])))
            ->assertOk()
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('items.0.id', $matching->id);

        $this->getJson(route('marketing.customers.workorders', array_replace($choices, ['wo_stages' => 'wait_approval'])))
            ->assertOk()
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('items.0.id', $waiting->id);
    }

    public function test_sales_workorder_date_filters_compare_calendar_days_before_pagination(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $this->grantMarketingAccess($admin);
        $customer = $this->createCustomer();
        $workorders = [];
        foreach (['lt' => '2026-11-04', 'eq' => '2026-11-05', 'gt' => '2026-11-06', 'none' => null] as $comparison => $date) {
            $workorders[$comparison] = $this->createWorkorder([
                'customer_id' => $customer->id,
                'wo_estimate_date' => $date,
                'approve_at' => $date ? $date.' 23:59:59' : null,
                'sales_invoice_date' => $date,
                'shipping_shipment_at' => $date,
            ]);
        }

        $this->actingAs($admin);
        foreach (['wo_estimate_date', 'wo_approval_date', 'wo_invoice_date', 'wo_ship_date'] as $filter) {
            foreach (['lt', 'gt', 'eq'] as $comparison) {
                $this->getJson(route('marketing.customers.workorders', [
                    'customer' => $customer, $filter => '05/Nov/2026', $filter.'_op' => $comparison, 'per_page' => 1,
                ]))->assertOk()->assertJsonPath('pagination.total', 1)->assertJsonPath('items.0.id', $workorders[$comparison]->id);
            }
        }

        $this->getJson(route('marketing.customers.workorders', [
            'customer' => $customer, 'wo_estimate_date' => '2026-11-05', 'wo_ship_date' => '06/nov/2026', 'wo_ship_date_op' => 'lt',
        ]))->assertOk()->assertJsonPath('pagination.total', 1)->assertJsonPath('items.0.id', $workorders['eq']->id);
        $this->getJson(route('marketing.customers.workorders', [
            'customer' => $customer, 'wo_approval_date' => '31/Feb/2026', 'wo_approval_date_op' => 'lt',
        ]))->assertOk()->assertJsonPath('pagination.total', 4);
        $this->getJson(route('marketing.customers.workorders', [
            'customer' => $customer, 'wo_invoice_date_op' => 'invalid',
        ]))->assertUnprocessable()->assertJsonValidationErrors('wo_invoice_date_op');
    }

    public function test_sales_lists_all_workorders_and_filters_by_customer_before_pagination(): void
    {
        $user = $this->createUserWithRole('Manager');
        $firstCustomer = $this->createCustomer(['name' => 'First Sales Customer']);
        $secondCustomer = $this->createCustomer(['name' => 'Second Sales Customer']);
        $first = $this->createWorkorder([
            'customer_id' => $firstCustomer->id,
            'open_at' => '2026-11-04 10:30:00',
            'approve_at' => '2026-11-06 15:30:00',
        ]);
        $first->forceFill(['expected_completion_date' => '2026-12-01'])->save();
        $second = $this->createWorkorder([
            'customer_id' => $secondCustomer->id,
            'open_at' => '2026-11-07 10:30:00',
            'approve_at' => null,
        ]);
        $second->forceFill(['done_at' => '2026-11-09'])->save();
        $this->createWorkorder(['customer_id' => $secondCustomer->id, 'is_draft' => true]);

        $route = 'marketing.workorders.index';
        $this->actingAs($user)->getJson(route($route))->assertForbidden();
        $this->grantMarketingAccess($user);

        $this->getJson(route($route, ['per_page' => 1, 'customer' => $firstCustomer->id]))
            ->assertOk()
            ->assertJsonPath('pagination.total', 2)
            ->assertJsonPath('pagination.next_page', 2)
            ->assertJsonPath('items.0.id', $second->id)
            ->assertJsonPath('items.0.is_complete', true)
            ->assertJsonPath('items.0.customer_name', $secondCustomer->name);

        $this->getJson(route($route, ['per_page' => 1, 'wo_customer_id' => $firstCustomer->id]))
            ->assertOk()
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('pagination.next_page', null)
            ->assertJsonPath('items.0.id', $first->id)
            ->assertJsonPath('items.0.is_complete', false)
            ->assertJsonPath('items.0.customer_name', $firstCustomer->name)
            ->assertJsonPath('items.0.received_date.iso', '2026-11-04')
            ->assertJsonPath('items.0.stage_date.iso', '2026-11-06')
            ->assertJsonPath('items.0.expected_completion_date.iso', '2026-12-01');

        $this->getJson(route($route, ['wo_q' => $secondCustomer->name]))
            ->assertOk()
            ->assertJsonPath('items.0.id', $second->id)
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('pagination.per_page', 50);
        $this->getJson(route($route, ['only_active' => 1, 'per_page' => 1]))
            ->assertOk()
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('pagination.next_page', null)
            ->assertJsonPath('items.0.id', $first->id);
        $this->getJson(route($route, ['only_active' => 1, 'wo_customer_id' => $secondCustomer->id]))
            ->assertOk()->assertJsonPath('pagination.total', 0)->assertJsonCount(0, 'items');
        $this->getJson(route('marketing.customers.workorders', ['customer' => $secondCustomer, 'only_active' => 1]))
            ->assertOk()->assertJsonPath('pagination.total', 0)->assertJsonCount(0, 'items');
        $this->getJson(route('marketing.customers.workorders', [
            'customer' => $firstCustomer, 'wo_customer_id' => $secondCustomer->id,
        ]))->assertOk()->assertJsonPath('items.0.id', $first->id)->assertJsonPath('pagination.total', 1);

        $this->get(route('marketing.index', ['tab' => 'all_workorders', 'page' => 2, 'per_page' => 1]))
            ->assertOk()
            ->assertViewHas('initialAllWorkorders', fn (array $result) =>
                $result['pagination']['current_page'] === 1
                && $result['pagination']['per_page'] === 50
                && $result['pagination']['total'] === 2
                && $result['items']->pluck('id')->all() === [$second->id, $first->id]);

        $this->postJson(route('user-ui-settings.store'), [
            'scope' => 'marketing.index', 'key' => 'workorders_only_active', 'value' => true,
        ])->assertOk();
        $this->get(route('marketing.index', ['tab' => 'all_workorders']))
            ->assertOk()
            ->assertViewHas('initialWorkordersOnlyActive', true)
            ->assertViewHas('initialAllWorkorders', fn (array $result) =>
                $result['pagination']['total'] === 1 && $result['items']->pluck('id')->all() === [$first->id]);
        $this->get(route('marketing.index', ['tab' => 'all_workorders', 'only_active' => 0]))
            ->assertOk()->assertViewHas('initialWorkordersOnlyActive', false);
        $this->get(route('marketing.index', [
            'tab' => 'workorders', 'customer' => $secondCustomer, 'wo' => $second->number, 'files' => 1,
        ]))->assertOk()->assertViewHas('initialWorkordersOnlyActive', false);

        $allFilters = [
            'wo_customer_id' => (string) $firstCustomer->id,
            'wo_q' => $firstCustomer->name,
            'wo_approval_date_op' => 'gt',
            'wo_estimate' => ['invalid'],
            'page' => 4,
        ];
        $customerFilters = ['wo_q' => 'Customer tab only', 'wo_awb' => 'AWB-901'];
        foreach (['all' => $allFilters, 'customer' => $customerFilters] as $view => $filters) {
            $this->postJson(route('user-ui-settings.store'), [
                'scope' => 'marketing.index', 'key' => 'workorders_filters_'.$view, 'value' => $filters,
            ])->assertOk();
        }

        $this->get(route('marketing.index', ['tab' => 'all_workorders']))
            ->assertOk()
            ->assertViewHas('savedWorkorderFilters', [
                'all' => array_diff_key($allFilters, array_flip(['page', 'wo_estimate'])),
                'customer' => $customerFilters,
            ])
            ->assertViewHas('initialWorkorderCustomer', fn ($customer) => $customer->is($firstCustomer))
            ->assertViewHas('initialAllWorkorderFilters', [
                'wo_customer_id' => (string) $firstCustomer->id, 'wo_q' => $firstCustomer->name, 'only_active' => 1,
            ])
            ->assertViewHas('initialAllWorkorders', fn (array $result) =>
                $result['pagination']['current_page'] === 1
                && $result['items']->pluck('id')->all() === [$first->id]);
    }

    public function test_sales_stage_history_replays_changes_with_their_audit_date_and_author(): void
    {
        $manager = $this->createUserWithRole('Manager', ['name' => 'Sales reviewer']);
        $technician = $this->createUserWithRole('Technician', ['name' => 'Shop technician']);
        $this->grantMarketingAccess($manager);
        $workorder = $this->createWorkorder();
        $labels = WorkStage::query()->pluck('name', 'workflow_key');
        $group = GeneralTask::firstOrCreate(['name' => 'Stage History Test']);
        $task = Task::firstOrCreate(['name' => 'Post Disassembly inspection'], ['general_task_id' => $group->id]);

        try {
            Carbon::setTestNow('2026-11-24 10:30:00');
            $this->actingAs($technician);
            $photo = app(\App\Services\Media\WorkorderPhotoStorageService::class)
                ->store($workorder, \Illuminate\Http\UploadedFile::fake()->image('disassembly.png', 40, 40), 'photos');

            Carbon::setTestNow('2026-11-25 11:35:00');
            $main = $workorder->main()->create(['user_id' => $technician->id, 'task_id' => $task->id,
                'general_task_id' => $task->general_task_id, 'date_finish' => '2026-11-23']);
            $url = route('marketing.workorders.stage-history', $workorder);
            $this->getJson($url)->assertForbidden();

            Carbon::setTestNow('2026-11-26 09:10:00');
            $this->flushSession();
            $this->actingAs($manager)->patchJson(route('marketing.workorders.approval.update', $workorder), ['approve_date' => '2026-11-26'])->assertOk();
            Carbon::setTestNow('2026-11-27 09:10:00');
            $this->patchJson(route('marketing.workorders.approval.update', $workorder), ['approve_date' => '2026-11-27'])->assertOk();
            Carbon::setTestNow('2026-11-28 13:20:00');
            $this->patchJson(route('marketing.workorders.approval.update', $workorder), ['approve_date' => null])->assertOk();
            Carbon::setTestNow('2026-11-29 15:30:00');
            $main->update(['ignore_row' => true]);
            Carbon::setTestNow('2026-11-30 08:45:00');
            $photo->delete();

            $this->getJson($url)->assertOk()->assertJsonCount(6, 'items')
                ->assertJsonPath('items.0.from', $labels['disassembly'])
                ->assertJsonPath('items.0.stage', null)
                ->assertJsonPath('items.0.author', $manager->selection_name)
                ->assertJsonPath('items.1.from', $labels['wait_records'])
                ->assertJsonPath('items.1.stage', $labels['disassembly'])
                ->assertJsonPath('items.2.from', $labels['ovh_in_process'])
                ->assertJsonPath('items.2.stage', $labels['wait_records'])
                ->assertJsonPath('items.3.stage', $labels['ovh_in_process'])
                ->assertJsonPath('items.3.date', '26/Nov/2026')
                ->assertJsonPath('items.4.stage', $labels['wait_records'])
                ->assertJsonPath('items.4.date', '25/Nov/2026')
                ->assertJsonPath('items.4.time', '11:35')
                ->assertJsonPath('items.4.author', $technician->selection_name)
                ->assertJsonPath('items.5.stage', $labels['disassembly'])
                ->assertJsonPath('items.5.author', $technician->selection_name);

            $legacy = $this->createWorkorder();
            Main::withoutEvents(fn () => $legacy->main()->create(['user_id' => $technician->id, 'task_id' => $task->id,
                'general_task_id' => $task->general_task_id, 'date_finish' => '2026-11-01']));
            $this->getJson(route('marketing.workorders.stage-history', $legacy))->assertOk()->assertJsonCount(1, 'items')
                ->assertJsonPath('items.0.stage', $labels['wait_records'])
                ->assertJsonPath('items.0.date', '01/Nov/2026')
                ->assertJsonPath('items.0.author', null)
                ->assertJsonPath('items.0.recorded_only', true);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_sales_initial_view_includes_only_the_current_sales_preferences(): void
    {
        $manager = $this->createUserWithRole('Manager');
        $otherUser = $this->createUserWithRole('Manager');
        $this->grantMarketingAccess($manager);
        $columnOrder = ['number', 'description', 'part'];

        foreach ([
            [$manager->id, 'marketing.index', 'active_tab', 'all_workorders'],
            [$manager->id, 'marketing.index', 'filters', ['q' => 'Company']],
            [$manager->id, 'workorders.index', 'active_tab', 'other_scope'],
            [$otherUser->id, 'marketing.index', 'customer_tab', 'contacts'],
            [$otherUser->id, 'marketing.index', 'workorders_column_order', ['number', 'part', 'description']],
        ] as [$userId, $scope, $key, $value]) {
            UserUiSetting::create(['user_id' => $userId, 'scope' => $scope, 'key' => $key, 'value' => $value]);
        }

        $this->actingAs($manager)->postJson(route('user-ui-settings.store'), [
            'scope' => 'marketing.index',
            'key' => 'workorders_column_order',
            'value' => $columnOrder,
        ])->assertOk();
        $this->postJson(route('user-ui-settings.store'), [
            'scope' => 'marketing.index',
            'key' => 'company_info_open',
            'value' => true,
        ])->assertOk();

        $this->get(route('marketing.index'))
            ->assertOk()
            ->assertViewHas('userUiSettingsInitial', fn (array $settings) => array_keys($settings) === ['marketing.index']
                && (array) $settings['marketing.index'] === [
                    'active_tab' => 'all_workorders',
                    'company_info_open' => true,
                    'filters' => ['q' => 'Company'],
                    'workorders_column_order' => $columnOrder,
                ]);
    }

    public function test_sales_invoice_paid_date_is_audited_and_filterable(): void
    {
        $accounting = $this->createUserWithRole('Manager', ['name' => 'Accounting QA']);
        $otherEditor = $this->createUserWithRole('Manager', ['name' => 'Sales QA']);
        $this->grantMarketingAccess($accounting);
        $workorder = $this->createWorkorder(['sales_invoice_date' => '2026-12-01']);
        $url = route('marketing.workorders.sales-fields.update', $workorder);
        $paid = ['sales_invoice_paid_at' => '02/Dec/2026', 'sales_invoice_date' => '01/Dec/2026'];
        $this->actingAs($otherEditor)->patchJson($url, $paid)->assertForbidden();
        $this->grantMarketingAccess($otherEditor);

        $this->flushSession();
        $this->travelTo(Carbon::parse('2026-12-04 10:15', config('app.timezone')));
        $this->actingAs($accounting)->patchJson($url, $paid)
            ->assertOk()
            ->assertJsonPath('workorder.sales_invoice_date.iso', '2026-12-01')
            ->assertJsonPath('workorder.sales_invoice_paid_at.display', '02/Dec/2026')
            ->assertJsonPath('workorder.invoice_paid_tooltip', 'Accounting QA · 04/Dec/2026 10:15');

        foreach ([route('marketing.workorders.index'), route('marketing.customers.workorders', $workorder->customer_id)] as $list) {
            $this->getJson($list.'?wo_invoice_paid=02%2FDec%2F2026&wo_invoice_paid_op=eq')
                ->assertOk()->assertJsonCount(1, 'items')
                ->assertJsonPath('items.0.invoice_paid_tooltip', 'Accounting QA · 04/Dec/2026 10:15');
        }

        $this->flushSession();
        $this->travelTo(Carbon::parse('2026-12-04 11:00', config('app.timezone')));
        $this->actingAs($otherEditor)->patchJson($url, $paid)
            ->assertOk()->assertJsonPath('workorder.invoice_paid_tooltip', 'Accounting QA · 04/Dec/2026 10:15');
        $this->patchJson($url, ['sales_invoice_date' => '01/Dec/2026'])
            ->assertOk()->assertJsonPath('workorder.sales_invoice_paid_at.iso', '2026-12-02');
        $this->patchJson($url, array_replace($paid, ['sales_invoice_paid_at' => '2026-02-31']))
            ->assertUnprocessable()->assertJsonValidationErrors('sales_invoice_paid_at');
        $this->patchJson($url, array_replace($paid, ['sales_invoice_paid_at' => '2026-12-03']))
            ->assertOk()->assertJsonPath('workorder.sales_invoice_paid_at.iso', '2026-12-03')
            ->assertJsonPath('workorder.invoice_paid_tooltip', 'Sales QA · 04/Dec/2026 11:00');

        $this->travelTo(Carbon::parse('2026-12-04 11:30', config('app.timezone')));
        $this->patchJson($url, array_replace($paid, ['sales_invoice_paid_at' => null]))
            ->assertOk()->assertJsonPath('workorder.sales_invoice_paid_at.iso', null)
            ->assertJsonPath('workorder.invoice_paid_tooltip', 'Sales QA · 04/Dec/2026 11:30');

        $changes = Activity::forSubject($workorder)->where('event', 'updated')
            ->whereJsonContainsKey('properties->attributes->sales_invoice_paid_at')->orderBy('id')->get();
        $this->assertCount(3, $changes);
        $this->assertSame([$accounting->id, $otherEditor->id, $otherEditor->id], $changes->pluck('causer_id')->all());
        $this->assertSame('2026-12-02', Carbon::parse($changes[1]->getExtraProperty('old.sales_invoice_paid_at'))->toDateString());
        $this->assertSame('2026-12-03', Carbon::parse($changes[1]->getExtraProperty('attributes.sales_invoice_paid_at'))->toDateString());
        $this->assertNull($changes[2]->getExtraProperty('attributes.sales_invoice_paid_at'));
    }

    public function test_marketing_workorder_sales_fields_can_be_updated(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $this->grantMarketingAccess($admin);

        $customer = $this->createCustomer(['name' => 'Sales Fields Customer']);
        $workorder = $this->createWorkorder([
            'customer_id' => $customer->id,
            'number' => 107777,
            'approve_at' => '2026-06-29 12:00:00',
        ]);

        $response = $this->actingAs($admin)->patchJson(route('marketing.workorders.sales-fields.update', $workorder), [
            'wo_terms' => 'NET 30',
            'wo_estimate_amount' => '$12,345',
            'sales_invoice_amount' => '$15,453',
            'sales_invoice_date' => '29/jun/2026',
            'shipping_shipment_at' => '01/jul/2026',
            'shipping_awb_no' => '1565df16565',
            'estimate_date' => '30/jun/2026',
        ]);

        $response->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('workorder.id', $workorder->id)
            ->assertJsonPath('workorder.status', 'OVH in Process')
            ->assertJsonPath('workorder.stage_color', '#cde1d4')
            ->assertJsonPath('workorder.terms', 'NET 30')
            ->assertJsonPath('workorder.estimate_amount.value', '12345.00')
            ->assertJsonPath('workorder.estimate_amount.display', '$12,345')
            ->assertJsonPath('workorder.estimate_date.iso', '2026-06-30')
            ->assertJsonPath('workorder.estimate_date.display', '30/Jun/2026')
            ->assertJsonPath('workorder.approval_date.iso', '2026-06-29')
            ->assertJsonPath('workorder.sales_invoice_amount.value', '15453.00')
            ->assertJsonPath('workorder.sales_invoice_amount.display', '$15,453')
            ->assertJsonPath('workorder.sales_invoice_date.iso', '2026-06-29')
            ->assertJsonPath('workorder.sales_invoice_date.display', '29/Jun/2026')
            ->assertJsonPath('workorder.shipping_shipment_at.iso', '2026-07-01')
            ->assertJsonPath('workorder.shipping_shipment_at.display', '01/Jul/2026')
            ->assertJsonPath('workorder.shipping_awb_no', '1565df16565');

        $this->assertDatabaseHas('workorders', [
            'id' => $workorder->id,
            'wo_terms' => 'NET 30',
            'wo_estimate_amount' => '12345.00',
            'wo_estimate_date' => '2026-06-30',
            'sales_invoice_amount' => '15453.00',
            'sales_invoice_date' => '2026-06-29',
            'shipping_shipment_at' => '2026-07-01',
            'shipping_awb_no' => '1565df16565',
        ]);

        $url = route('marketing.workorders.sales-fields.update', $workorder);
        $this->patchJson($url, ['wo_terms' => 'NET 60', 'approve_date' => '31/Feb/2026'])
            ->assertUnprocessable()->assertJsonValidationErrors('approve_date');
        $this->assertSame('NET 30', $workorder->fresh()->wo_terms);

        $this->travelTo(Carbon::parse('2026-11-26 12:30:00'));
        $this->patchJson($url, ['wo_terms' => 'NET 60', 'approve_date' => '01/Jul/2026'])->assertOk()
            ->assertJsonPath('workorder.terms', 'NET 60')
            ->assertJsonPath('workorder.approval_date.iso', '2026-07-01')
            ->assertJsonPath('workorder.approval_tooltip', '26/Nov/2026 · '.$admin->name);
        $this->patchJson($url, ['wo_terms' => 'NET 60', 'approve_date' => null])->assertOk()
            ->assertJsonPath('workorder.approval_date.iso', null)
            ->assertJsonPath('workorder.approval_tooltip', '26/Nov/2026 · '.$admin->name);
        $this->assertNull($workorder->fresh()->approve_at);
        $this->travelBack();
    }

    public function test_marketing_managers_can_share_private_workorder_files_and_mark_them_read(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-14 10:30:00'));
        Notification::fake();
        File::cleanDirectory(base_path('codex-test-runtime/disks/private'));

        try {
            $uploader = $this->createUserWithRole('Admin');
            $recipient = $this->createUserWithRole('Manager');
            $this->grantMarketingAccess($uploader);
            $this->grantMarketingAccess($recipient);

            $customer = $this->createCustomer(['name' => 'Manager File Customer']);
            $workorder = $this->createWorkorder([
                'customer_id' => $customer->id,
                'number' => 107781,
            ]);

            $upload = $this->actingAs($uploader)->post(route('marketing.workorders.files.store', $workorder), [
                'files' => [$this->makeUploadedFile('customer-approval.pdf', '%PDF-1.4 approval', 'application/pdf')],
                'category' => 'customer_approval',
                'display_name' => 'Signed Customer Approval.pdf',
                'comment' => 'Approved estimate received.',
                'recipient_ids' => [$recipient->id],
                'send_email' => '0',
            ], ['Accept' => 'application/json']);

            $upload->assertCreated()
                ->assertJsonPath('manager_files.0.display_name', 'Signed Customer Approval.pdf')
                ->assertJsonPath('manager_files.0.category_label', 'Customer Approval')
                ->assertJsonPath('manager_files.0.uploaded_at', '14/Jul/2026 10:30')
                ->assertJsonPath('manager_files.0.notification_label', 'In-app only')
                ->assertJsonMissingPath('manager_files.0.version_number')
                ->assertJsonPath('summary.manager_count', 1);

            $marketingFile = MarketingWoFile::query()->firstOrFail();
            $this->assertSame('private', $marketingFile->media->disk);
            $this->assertDatabaseHas('marketing_wo_file_recipients', [
                'marketing_wo_file_id' => $marketingFile->id,
                'user_id' => $recipient->id,
                'email_requested' => false,
            ]);
            $uploadLog = Activity::forSubject($marketingFile)->forEvent('created')->latest('id')->firstOrFail();
            $this->assertSame($uploader->id, (int) $uploadLog->causer_id);
            $this->assertFalse($uploadLog->getExtraProperty('email_requested'));
            $this->assertSame($recipient->id, $uploadLog->getExtraProperty('recipients.0.user_id'));
            $this->assertTrue($uploadLog->getExtraProperty('recipients.0.in_app_notified'));

            Notification::assertSentTo($recipient, NewMessageNotification::class, function (NewMessageNotification $notification) use ($workorder, $marketingFile): bool {
                return $notification->event === 'uploaded'
                    && $notification->type === 'marketing_file'
                    && $notification->url === route('marketing.workorders.files.open', [$workorder, $marketingFile])
                    && str_contains($notification->text, 'W' . $workorder->number);
            });

            $this->flushSession();
            $this->actingAs($recipient)->getJson(route('marketing.customers.workorders', $customer))
                ->assertOk()
                ->assertJsonPath('items.0.marketing_file_count', 1)
                ->assertJsonPath('items.0.marketing_unread_file_count', 1);

            $this->actingAs($recipient)->getJson(route('marketing.workorders.files.index', $workorder))
                ->assertOk()
                ->assertJsonPath('manager_files.0.id', $marketingFile->id)
                ->assertJsonPath('summary.unread_count', 0);

            $this->assertDatabaseHas('marketing_wo_file_reads', [
                'marketing_wo_file_id' => $marketingFile->id,
                'user_id' => $recipient->id,
                'read_at' => '2026-07-14 10:30:00',
            ]);

            $deleteUrl = route('marketing.workorders.files.destroy', [$workorder, $marketingFile]);
            $this->deleteJson($deleteUrl)->assertForbidden();

            $this->flushSession();
            $this->actingAs($uploader)->deleteJson($deleteUrl)
                ->assertOk()
                ->assertJsonPath('ok', true)
                ->assertJsonPath('summary.manager_count', 0)
                ->assertJsonPath('summary.unread_count', 0)
                ->assertJsonCount(0, 'manager_files');
            $this->assertSoftDeleted($marketingFile);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_marketing_workorder_files_notify_after_upload_without_duplicating_recipients(): void
    {
        Notification::fake();
        $uploader = $this->createUserWithRole('Admin');
        $recipient = $this->createUserWithRole('Manager');
        $this->grantMarketingAccess($uploader);
        $this->grantMarketingAccess($recipient);
        $workorder = $this->createWorkorder();

        $upload = $this->actingAs($uploader)->post(route('marketing.workorders.files.store', $workorder), [
            'files' => [$this->makeUploadedFile('estimate.pdf', '%PDF-1.4 estimate', 'application/pdf')],
            'category' => 'estimate',
        ], ['Accept' => 'application/json'])->assertCreated();
        $ids = $upload->json('uploaded_file_ids');
        $file = MarketingWoFile::findOrFail($ids[0]);
        $this->assertCount(1, $ids);
        $this->assertFalse($file->recipients()->exists());
        Notification::assertNothingSent();

        $url = route('marketing.workorders.files.notify', $workorder);
        $data = ['file_ids' => $ids, 'recipient_ids' => [$recipient->id], 'send_email' => true];
        $this->postJson($url, $data)->assertOk()->assertJsonPath('manager_files.0.notification_label', 'Email pending for 1');
        $this->postJson($url, $data)->assertOk();
        Notification::assertSentToTimes($recipient, NewMessageNotification::class, 1);
        $this->assertSame(1, $file->recipients()->count());
        $this->assertTrue($file->recipients()->firstOrFail()->email_requested);
        $this->assertSame(1, Activity::forSubject($file)->forEvent('notifications_requested')->count());

        $this->flushSession();
        $this->actingAs($recipient)->postJson($url, $data)->assertNotFound();
    }

    public function test_marketing_workorder_file_email_is_optional_and_sent_by_scheduler_command(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-14 10:40:00'));
        Notification::fake();
        Mail::fake();
        File::cleanDirectory(base_path('codex-test-runtime/disks/private'));

        try {
            $uploader = $this->createUserWithRole('Admin');
            $recipient = $this->createUserWithRole('Manager');
            $this->grantMarketingAccess($uploader);
            $this->grantMarketingAccess($recipient);

            $customer = $this->createCustomer(['name' => 'Manager File Email Customer']);
            $workorder = $this->createWorkorder([
                'customer_id' => $customer->id,
                'number' => 107782,
            ]);

            $this->actingAs($uploader)->post(route('marketing.workorders.files.store', $workorder), [
                'files' => [$this->makeUploadedFile('estimate.pdf', '%PDF-1.4 estimate', 'application/pdf')],
                'category' => 'estimate',
                'comment' => 'Updated commercial estimate.',
                'recipient_ids' => [$recipient->id],
                'send_email' => '1',
            ], ['Accept' => 'application/json'])->assertCreated();

            $marketingFile = MarketingWoFile::query()->firstOrFail();
            $openUrl = route('marketing.workorders.files.open', [$workorder, $marketingFile]);
            $outbox = $marketingFile->recipients()->firstOrFail();
            $this->assertTrue($outbox->email_requested);
            $this->assertNull($outbox->email_sent_at);

            $this->artisan('marketing:send-wo-file-emails')->assertExitCode(0);

            Mail::assertSent(MarketingWoFileMail::class, function (MarketingWoFileMail $mail) use ($marketingFile, $recipient, $openUrl): bool {
                $mail->build();
                $html = view($mail->view, $mail->buildViewData())->render();
                $this->assertStringContainsString('href="' . $openUrl . '"', $html);
                $this->assertStringContainsString('Open file in AVIA', $html);

                return $mail->marketingFile->is($marketingFile) && $mail->hasTo($recipient->email);
            });
            $this->assertNotNull($outbox->fresh()->email_sent_at);
            $emailLog = Activity::forSubject($marketingFile)->forEvent('email_sent')->firstOrFail();
            $this->assertSame($recipient->id, $emailLog->getExtraProperty('recipient_user_id'));
            $this->assertSame(1, $emailLog->getExtraProperty('attempt'));

            $workbook = new Spreadsheet;
            $workbook->getActiveSheet()->setCellValue('A1', 'Estimate');
            ob_start();
            (new Xlsx($workbook))->save('php://output');
            $spreadsheet = $this->post(route('marketing.workorders.files.store', $workorder), [
                'files' => [$this->makeUploadedFile('quote.xlsx', ob_get_clean(), 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')],
                'category' => 'estimate',
            ], ['Accept' => 'application/json'])->assertCreated()->json('uploaded_file_ids.0');

            $this->flushSession();
            $openFile = $this->actingAs($recipient)->get($openUrl)->assertOk()->assertHeader('content-type', 'application/pdf');
            $this->assertStringContainsString('%PDF-1.4 estimate', file_get_contents($openFile->baseResponse->getFile()->getPathname()));
            $this->assertDatabaseHas('marketing_wo_file_reads', [
                'marketing_wo_file_id' => $marketingFile->id,
                'user_id' => $recipient->id,
            ]);
            $this->assertDatabaseMissing('marketing_wo_file_reads', [
                'marketing_wo_file_id' => $spreadsheet,
                'user_id' => $recipient->id,
            ]);
            $this->get(route('marketing.workorders.files.open', [$workorder, $spreadsheet]))->assertDownload('quote.xlsx');
            $this->get(route('marketing.workorders.files.open', [$this->createWorkorder(), $marketingFile]))->assertNotFound();
            $this->withUnencryptedCookie('viewport_mobile', '1')->get($openUrl)->assertOk()->assertHeader('content-type', 'application/pdf');

            $this->flushSession();
            $this->actingAs($this->createUserWithRole('Technician'))->get($openUrl)->assertForbidden();
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_marketing_estimate_date_sends_the_saved_template_immediately_on_first_entry(): void
    {
        Mail::fake();
        Carbon::setTestNow(Carbon::parse('2026-06-30 08:15:00'));

        try {
            $admin = $this->createUserWithRole('Admin');
            $this->grantMarketingAccess($admin);

            ProjectSetting::setMarketingWoEstimateEmailSettings(
                ['sales@example.test'],
                'New estimate {workorder_no} for {customer_name}',
                "Estimate entered on {wo_estimate_date}.\n<draft>\n\n{workorder_details}",
                sendImmediately: true,
            );

            $customer = $this->createCustomer(['name' => 'Estimate Alert Customer']);
            $workorder = $this->createWorkorder([
                'customer_id' => $customer->id,
                'number' => 107778,
                'open_at' => '2026-06-15',
                'wo_estimate_date' => null,
            ]);

            $url = route('marketing.workorders.sales-fields.update', $workorder);
            $response = $this->actingAs($admin)->patchJson($url, [
                'estimate_date' => '02/jul/2026',
            ]);

            $response->assertOk()
                ->assertJsonPath('workorder.estimate_date.iso', '2026-07-02')
                ->assertJsonPath('workorder.estimate_date.display', '02/Jul/2026');

            $this->assertDatabaseHas('marketing_wo_estimate_notifications', [
                'workorder_id' => $workorder->id,
                'customer_id' => $customer->id,
                'estimate_date' => '2026-07-02',
                'due_at' => now()->toDateTimeString(),
                'sent_at' => now()->toDateTimeString(),
            ]);
            Mail::assertSent(MarketingWoEstimateDateMail::class, function (MarketingWoEstimateDateMail $mail): bool {
                $mail->build();
                $html = view($mail->view, $mail->viewData)->render();

                return $mail->hasTo('sales@example.test')
                    && $mail->subject === 'New estimate W107778 for Estimate Alert Customer'
                    && str_contains($html, 'Estimate entered on 02/Jul/2026.')
                    && str_contains($html, '&lt;draft&gt;')
                    && str_contains($html, 'Open workorder');
            });

            $this->patchJson($url, ['estimate_date' => '02/Jul/2026'])->assertOk();
            $this->patchJson($url, ['estimate_date' => '03/Jul/2026'])->assertOk();
            $this->artisan('marketing:send-wo-estimate-date-emails')->assertExitCode(0);
            Mail::assertSent(MarketingWoEstimateDateMail::class, 1);
            $this->assertDatabaseMissing('marketing_wo_estimate_notifications', [
                'workorder_id' => $workorder->id,
                'sent_at' => null,
            ]);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_marketing_estimate_sends_once_on_estimate_date_with_zero_days_and_immediate_off(): void
    {
        Mail::fake();
        $salesUser = $this->createUserWithRole('Manager');
        $this->grantMarketingAccess($salesUser);
        $workorder = $this->createWorkorder();
        $this->actingAs($salesUser)->patchJson(route('marketing.settings.wo-estimate-email.update'), [
            'marketing_wo_estimate_email_recipients' => 'sales@example.test',
            'subject_template' => null,
            'body_template' => null,
            'repeat_every_days' => 0,
            'repeat_enabled' => true,
        ])->assertOk()->assertJsonPath('send_immediately', false)->assertJsonPath('repeat_enabled', false);

        $this->travelTo(Carbon::parse('2026-06-30 12:00:00'));
        $this->patchJson(route('marketing.workorders.sales-fields.update', $workorder), [
            'estimate_date' => '02/Jul/2026',
        ])->assertOk();
        $this->artisan('marketing:send-wo-estimate-date-emails')->assertExitCode(0);
        Mail::assertNothingSent();
        $this->assertDatabaseHas('marketing_wo_estimate_notifications', [
            'workorder_id' => $workorder->id,
            'due_at' => '2026-07-02 00:00:00',
            'sent_at' => null,
        ]);

        $this->travelTo(Carbon::parse('2026-07-02 07:20:00'));
        $this->artisan('marketing:send-wo-estimate-date-emails')->assertExitCode(0);
        $this->artisan('marketing:send-wo-estimate-date-emails')->assertExitCode(0);
        Mail::assertSent(MarketingWoEstimateDateMail::class, 1);
        $this->assertDatabaseMissing('marketing_wo_estimate_notifications', [
            'workorder_id' => $workorder->id,
            'sent_at' => null,
        ]);
        $this->travelBack();
    }

    public function test_marketing_wo_estimate_date_can_send_later_and_repeat_until_approval(): void
    {
        Mail::fake();
        $salesUser = $this->createUserWithRole('Manager');
        $this->grantMarketingAccess($salesUser);
        $workorder = $this->createWorkorder(['wo_estimate_date' => null]);
        ProjectSetting::setMarketingWoEstimateEmailSettings(
            ['sales@example.test'],
            sendImmediately: false,
            repeatEveryDays: 3,
            repeatEnabled: true,
        );

        $this->travelTo(Carbon::parse('2026-06-30 12:00:00'));
        $this->actingAs($salesUser)->patchJson(route('marketing.workorders.sales-fields.update', $workorder), [
            'estimate_date' => '02/Jul/2026',
        ])->assertOk();
        $pending = MarketingWoEstimateNotification::query()->where('workorder_id', $workorder->id)->whereNull('sent_at');
        $this->assertSame('2026-07-05 00:00:00', $pending->firstOrFail()->due_at->toDateTimeString());
        Mail::assertNothingSent();

        $this->travelTo(Carbon::parse('2026-07-05 07:20:00'));
        $this->artisan('marketing:send-wo-estimate-date-emails')->assertExitCode(0);
        $this->artisan('marketing:send-wo-estimate-date-emails')->assertExitCode(0);
        Mail::assertSent(MarketingWoEstimateDateMail::class, 1);
        $this->assertSame(1, $pending->count());
        $this->assertSame('2026-07-08 00:00:00', $pending->firstOrFail()->due_at->toDateTimeString());

        $this->patchJson(route('marketing.settings.wo-estimate-email.update'), [
            'marketing_wo_estimate_email_recipients' => 'sales@example.test',
            'subject_template' => null,
            'body_template' => null,
            'repeat_every_days' => 2,
        ])->assertOk()->assertJsonPath('send_immediately', false);
        $this->assertSame('2026-07-07 00:00:00', $pending->firstOrFail()->due_at->toDateTimeString());

        $this->travelTo(Carbon::parse('2026-07-07 07:20:00'));
        $this->artisan('marketing:send-wo-estimate-date-emails')->assertExitCode(0);
        Mail::assertSent(MarketingWoEstimateDateMail::class, 2);

        $this->patchJson(route('marketing.workorders.approval.update', $workorder), [
            'approve_date' => '07/Jul/2026',
        ])->assertOk();
        $this->travelTo(Carbon::parse('2026-07-09 07:20:00'));
        $this->artisan('marketing:send-wo-estimate-date-emails')->assertExitCode(0);
        Mail::assertSent(MarketingWoEstimateDateMail::class, 2);
        $this->assertSame(0, $pending->count());
        $this->travelBack();
    }

    public function test_marketing_wo_estimate_date_email_command_sends_due_mail(): void
    {
        Mail::fake();
        Carbon::setTestNow(Carbon::parse('2026-06-30 07:20:00'));

        try {
            ProjectSetting::setMarketingWoEstimateEmailSettings([
                'sales@example.test',
                'manager@example.test',
            ]);

            $customer = $this->createCustomer(['name' => 'Email Alert Customer']);
            $workorder = $this->createWorkorder([
                'customer_id' => $customer->id,
                'number' => 107779,
                'open_at' => '2026-06-30',
                'wo_terms' => 'NET 15',
                'wo_estimate_amount' => '4200.00',
                'wo_estimate_date' => '2026-06-30',
                'customer_po' => 'RO-107779',
            ]);

            $notification = MarketingWoEstimateNotification::query()->create([
                'workorder_id' => $workorder->id,
                'customer_id' => $customer->id,
                'estimate_date' => '2026-06-30',
                'triggered_at' => now()->subHour(),
                'due_at' => now()->subMinute(),
            ]);

            $this->artisan('marketing:send-wo-estimate-date-emails')->assertExitCode(0);

            Mail::assertSent(MarketingWoEstimateDateMail::class, function (MarketingWoEstimateDateMail $mail) use ($notification) {
                $mail->build();
                $html = view($mail->view, $mail->viewData)->render();
                $this->assertSame('WO Waiting Approval reminder after 5 days: W107779 / Email Alert Customer', $mail->subject);
                $this->assertStringContainsString('This WO is still Waiting Approval after its WO Estimate Date.', $html);
                $this->assertStringContainsString('30/Jun/2026', $html);
                $this->assertStringContainsString('$4,200.00', $html);
                $this->assertStringContainsString('Open workorder', $html);
                $this->assertStringContainsString('Open marketing customer', $html);

                return $mail->notification->is($notification) && $mail->hasTo('sales@example.test');
            });
            Mail::assertSent(MarketingWoEstimateDateMail::class, function (MarketingWoEstimateDateMail $mail) use ($notification) {
                return $mail->notification->is($notification) && $mail->hasTo('manager@example.test');
            });

            $notification->refresh();
            $this->assertNotNull($notification->sent_at);
            $this->assertSame(['sales@example.test', 'manager@example.test'], $notification->recipients);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_marketing_wo_estimate_date_retry_skips_an_address_that_already_received_the_email(): void
    {
        $salesUser = $this->createUserWithRole('Manager');
        $this->grantMarketingAccess($salesUser);
        $workorder = $this->createWorkorder();
        ProjectSetting::setMarketingWoEstimateEmailSettings(['sales@example.test', 'manager@example.test'], sendImmediately: true);

        $success = \Mockery::mock(\Illuminate\Mail\PendingMail::class);
        $success->shouldReceive('send')->twice()->with(\Mockery::type(MarketingWoEstimateDateMail::class));
        $failure = \Mockery::mock(\Illuminate\Mail\PendingMail::class);
        $failure->shouldReceive('send')->once()->andThrow(new \RuntimeException('Transport unavailable'));
        Mail::shouldReceive('to')->once()->with('sales@example.test')->andReturn($success);
        Mail::shouldReceive('to')->twice()->with('manager@example.test')->andReturn($failure, $success);

        $this->actingAs($salesUser)->patchJson(route('marketing.workorders.sales-fields.update', $workorder), [
            'estimate_date' => '02/Jul/2026',
        ])->assertOk();

        $notification = MarketingWoEstimateNotification::query()->where('workorder_id', $workorder->id)->firstOrFail();
        $this->assertNull($notification->sent_at);
        $this->assertSame(['sales@example.test'], $notification->recipients);
        $this->assertSame('Transport unavailable', $notification->mail_error);

        $this->artisan('marketing:send-wo-estimate-date-emails')->assertExitCode(0);
        $notification->refresh();
        $this->assertNotNull($notification->sent_at);
        $this->assertNull($notification->mail_error);
        $this->assertSame(['sales@example.test', 'manager@example.test'], $notification->recipients);
    }

    public function test_marketing_wo_estimate_date_email_skips_workorder_that_is_no_longer_waiting_approval(): void
    {
        Mail::fake();
        Carbon::setTestNow(Carbon::parse('2026-07-05 07:20:00'));

        try {
            ProjectSetting::setMarketingWoEstimateEmailSettings(['sales@example.test']);

            $customer = $this->createCustomer(['name' => 'Approved Estimate Customer']);
            $workorder = $this->createWorkorder([
                'customer_id' => $customer->id,
                'number' => 107780,
                'open_at' => '2026-06-30',
                'wo_estimate_date' => '2026-07-02',
                'approve_at' => '2026-07-04 12:00:00',
            ]);

            $notification = MarketingWoEstimateNotification::query()->create([
                'workorder_id' => $workorder->id,
                'customer_id' => $customer->id,
                'estimate_date' => '2026-07-02',
                'triggered_at' => now()->subDays(3),
                'due_at' => now()->subMinute(),
            ]);

            $this->artisan('marketing:send-wo-estimate-date-emails')->assertExitCode(0);

            Mail::assertNothingSent();
            $this->assertDatabaseMissing('marketing_wo_estimate_notifications', [
                'id' => $notification->id,
            ]);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_marketing_customer_sales_report_endpoint_returns_selected_customer_workorders(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $this->grantMarketingAccess($admin);

        $customer = $this->createCustomer(['name' => 'Sales Report Customer']);
        $otherCustomer = $this->createCustomer(['name' => 'Other Sales Customer']);
        $plane = $this->createPlane(['type' => 'E170']);
        $manual = $this->createManual(['planes_id' => $plane->id]);
        $unit = $this->createUnit([
            'manual_id' => $manual->id,
            'part_number' => '2309-2200-153',
            'description' => 'MLG Shock Strut',
        ]);

        $this->createWorkorder([
            'customer_id' => $customer->id,
            'unit_id' => $unit->id,
            'number' => 107548,
            'serial_number' => 'DL5263',
            'description' => 'MLG Shock Strut',
            'open_at' => '2026-05-01 08:00:00',
            'sales_invoice_amount' => '15453.00',
            'sales_invoice_date' => '2026-06-29',
        ]);

        $this->createWorkorder([
            'customer_id' => $otherCustomer->id,
            'unit_id' => $unit->id,
            'number' => 107549,
            'serial_number' => 'DL5264',
            'description' => 'Other Customer Unit',
            'open_at' => '2026-05-01 08:00:00',
        ]);

        $response = $this->actingAs($admin)->getJson(route('marketing.customers.sales-report', [
            'customer' => $customer,
            'date_from' => '2026-01-01',
            'date_to' => '2026-12-31',
        ]));

        $response->assertOk()
            ->assertJsonPath('report_type', 'customer')
            ->assertJsonPath('rows.0.company', 'Sales Report Customer')
            ->assertJsonPath('rows.0.aircraft_type', 'E170')
            ->assertJsonPath('rows.0.wo_number', 'W107548')
            ->assertJsonPath('rows.0.part_number', '2309-2200-153')
            ->assertJsonPath('rows.0.serial_number', 'DL5263')
            ->assertJsonPath('rows.0.description', 'MLG Shock Strut')
            ->assertJsonPath('rows.0.invoiced_amount', 15453)
            ->assertJsonPath('rows.0.invoice_date', '2026-06-29')
            ->assertJsonPath('rows.0.date_label', '29/Jun/2026')
            ->assertJsonPath('warning', null);

        $this->assertStringNotContainsString('W107549', $response->getContent());
    }

    public function test_marketing_aircraft_sales_report_endpoint_returns_selected_aircraft_workorders(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $this->grantMarketingAccess($admin);

        $selectedPlane = $this->createPlane(['type' => 'E170']);
        $otherPlane = $this->createPlane(['type' => 'CRJ900']);
        $selectedManual = $this->createManual(['planes_id' => $selectedPlane->id]);
        $otherManual = $this->createManual(['planes_id' => $otherPlane->id]);
        $selectedUnit = $this->createUnit([
            'manual_id' => $selectedManual->id,
            'part_number' => '2309-2200-154',
            'description' => 'MLG Shock Strut',
        ]);
        $otherUnit = $this->createUnit([
            'manual_id' => $otherManual->id,
            'part_number' => '999-OTHER',
            'description' => 'Other Plane Unit',
        ]);

        $customer = $this->createCustomer(['name' => 'Jazz Aviation']);
        $secondCustomer = $this->createCustomer(['name' => 'Regional One']);

        $this->createWorkorder([
            'customer_id' => $customer->id,
            'unit_id' => $selectedUnit->id,
            'number' => 107560,
            'serial_number' => 'DL5264',
            'description' => 'MLG Shock Strut',
            'open_at' => '2026-03-01 08:00:00',
            'sales_invoice_amount' => '4200.00',
            'sales_invoice_date' => '2026-03-10',
        ]);

        $this->createWorkorder([
            'customer_id' => $secondCustomer->id,
            'unit_id' => $selectedUnit->id,
            'number' => 107561,
            'serial_number' => 'DL5265',
            'description' => 'NLG Shock Strut',
            'open_at' => '2026-03-02 08:00:00',
            'sales_invoice_amount' => '5100.00',
            'sales_invoice_date' => '2026-03-11',
        ]);

        $this->createWorkorder([
            'customer_id' => $customer->id,
            'unit_id' => $otherUnit->id,
            'number' => 107562,
            'serial_number' => 'OTHER-SN',
            'description' => 'Should Not Show',
            'open_at' => '2026-03-03 08:00:00',
        ]);

        $response = $this->actingAs($admin)->getJson(route('marketing.sales-report.aircraft', [
            'plane_id' => $selectedPlane->id,
            'date_from' => '2026-01-01',
            'date_to' => '2026-12-31',
        ]));

        $response->assertOk()
            ->assertJsonPath('report_type', 'aircraft')
            ->assertJsonPath('rows.0.aircraft_type', 'E170')
            ->assertJsonPath('rows.0.company', 'Jazz Aviation')
            ->assertJsonPath('rows.0.wo_number', 'W107560')
            ->assertJsonPath('rows.1.company', 'Regional One')
            ->assertJsonPath('rows.1.wo_number', 'W107561');

        $this->assertStringNotContainsString('W107562', $response->getContent());
        $this->assertStringNotContainsString('Should Not Show', $response->getContent());
    }

    public function test_marketing_component_sales_report_endpoint_returns_all_part_numbers_for_selected_manual(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $this->grantMarketingAccess($admin);

        $plane = $this->createPlane(['type' => 'E170']);
        $selectedManual = $this->createManual([
            'planes_id' => $plane->id,
            'number' => '32-21-15',
            'title' => 'MLG Shock Strut',
        ]);
        $otherManual = $this->createManual([
            'planes_id' => $plane->id,
            'number' => '32-21-16',
            'title' => 'NLG Shock Strut',
        ]);
        $firstUnit = $this->createUnit([
            'manual_id' => $selectedManual->id,
            'part_number' => '2309-2200-153',
        ]);
        $secondUnit = $this->createUnit([
            'manual_id' => $selectedManual->id,
            'part_number' => '2309-2200-154',
        ]);
        $otherUnit = $this->createUnit([
            'manual_id' => $otherManual->id,
            'part_number' => '999-OTHER',
        ]);
        $firstCustomer = $this->createCustomer(['name' => 'Jazz Aviation']);
        $secondCustomer = $this->createCustomer(['name' => 'Regional One']);

        $this->createWorkorder([
            'customer_id' => $firstCustomer->id,
            'unit_id' => $firstUnit->id,
            'number' => 107563,
            'description' => 'MLG Shock Strut',
            'sales_invoice_amount' => '4200.00',
            'sales_invoice_date' => '2026-03-12',
        ]);
        $this->createWorkorder([
            'customer_id' => $secondCustomer->id,
            'unit_id' => $secondUnit->id,
            'number' => 107564,
            'description' => 'MLG Shock Strut',
            'sales_invoice_amount' => '5100.00',
            'sales_invoice_date' => '2026-03-13',
        ]);
        $this->createWorkorder([
            'customer_id' => $firstCustomer->id,
            'unit_id' => $otherUnit->id,
            'number' => 107565,
            'description' => 'Should Not Show',
            'sales_invoice_amount' => '9900.00',
            'sales_invoice_date' => '2026-03-14',
        ]);

        $response = $this->actingAs($admin)->getJson(route('marketing.sales-report.component', [
            'manual_id' => $selectedManual->id,
            'date_from' => '2026-01-01',
            'date_to' => '2026-12-31',
        ]));

        $response->assertOk()
            ->assertJsonPath('report_type', 'component')
            ->assertJsonPath('title', 'Sales Report - Components')
            ->assertJsonPath('note', 'Report based on one component')
            ->assertJsonPath('rows.0.aircraft_type', 'E170')
            ->assertJsonPath('rows.0.part_number', '2309-2200-153')
            ->assertJsonPath('rows.1.part_number', '2309-2200-154')
            ->assertJsonCount(2, 'rows');

        $this->assertStringNotContainsString('W107565', $response->getContent());
    }

    public function test_marketing_changes_are_logged_with_human_readable_values(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $this->grantMarketingAccess($admin);

        $customer = $this->createCustomer(['name' => 'Readable Logs Inc']);
        $mro = MarketingCompanyType::query()->firstOrCreate(['name' => 'MRO'], ['sort_order' => 10]);
        $oem = MarketingCompanyType::query()->firstOrCreate(['name' => 'OEM'], ['sort_order' => 20]);
        $regional = MarketingSegment::query()->firstOrCreate(['name' => 'Regional'], ['sort_order' => 10]);
        $business = MarketingSegment::query()->firstOrCreate(['name' => 'Business'], ['sort_order' => 20]);
        $canada = Country::query()->firstOrCreate(['alpha2' => 'CA'], ['name' => 'Canada', 'sort_order' => 10, 'active' => true]);
        $atr = $this->createPlane(['type' => 'ATR-42']);
        $cl = $this->createPlane(['type' => 'CL601']);

        $this->actingAs($admin)->patchJson(route('marketing.customers.profile.update', $customer), [
            'name' => 'Readable Logs Canada',
            'lifecycle_status' => CustomerMarketingProfile::STATUS_EXISTING,
            'country_id' => $canada->id,
            'city' => 'Toronto',
            'state_province' => 'Ontario',
            'street_address' => '100 King Street',
            'company_notes' => 'Initial instruction set.',
            'company_type_id' => $mro->id,
            'segment_id' => $regional->id,
            'terms_label' => 'NET 30',
            'aircraft_ids' => [$atr->id],
        ])->assertOk();

        $this->actingAs($admin)->patchJson(route('marketing.customers.profile.update', $customer->fresh()), [
            'name' => 'Readable Logs Canada',
            'lifecycle_status' => CustomerMarketingProfile::STATUS_POTENTIAL,
            'country_id' => $canada->id,
            'city' => 'Montreal',
            'state_province' => 'Quebec',
            'street_address' => '200 Rue Saint-Jacques',
            'company_notes' => 'Route invoices to accounting.',
            'company_type_id' => $oem->id,
            'segment_id' => $business->id,
            'terms_label' => 'Pre-Payment',
            'aircraft_ids' => [$atr->id, $cl->id],
        ])->assertOk();

        $activity = Activity::query()
            ->where('log_name', 'marketing')
            ->where('description', 'Marketing company updated')
            ->latest('id')
            ->first();

        $this->assertNotNull($activity);
        $props = $activity->properties->toArray();

        $this->assertSame('Readable Logs Canada', $props['customer']);
        $this->assertSame('MRO', $props['old']['type']);
        $this->assertSame('OEM', $props['new']['type']);
        $this->assertSame('Regional', $props['old']['segment']);
        $this->assertSame('Business', $props['new']['segment']);
        $this->assertSame('Montreal', $props['new']['city']);
        $this->assertSame('Quebec', $props['new']['state/province']);
        $this->assertSame('200 Rue Saint-Jacques', $props['new']['street address']);
        $this->assertSame('Route invoices to accounting.', $props['new']['company notes']);
        $this->assertSame('ATR-42', $props['old']['aircraft']);
        $this->assertSame('ATR-42, CL601', $props['new']['aircraft']);
        $this->assertSame('Pre-Payment', $props['new']['terms']);
    }

    public function test_marketing_contact_and_note_create_delete_actions_are_logged(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $this->grantMarketingAccess($admin);

        $customer = $this->createCustomer(['name' => 'Audit Trail Customer']);

        $contactResponse = $this->actingAs($admin)->postJson(route('marketing.contacts.store', $customer), [
            'first_name' => 'Jane',
            'last_name' => 'Buyer',
            'position' => 'Purchasing',
            'email' => 'jane.buyer@example.test',
            'phone' => '555-0100',
            'is_primary' => true,
        ]);

        $contactResponse->assertCreated()
            ->assertJsonPath('contact.full_name', 'Jane Buyer');
        $contactId = (int) $contactResponse->json('contact.id');

        $contactCreated = Activity::query()
            ->where('log_name', 'marketing')
            ->where('description', 'Marketing contact created')
            ->latest('id')
            ->first();

        $this->assertNotNull($contactCreated);
        $this->assertSame($admin->id, $contactCreated->causer_id);
        $this->assertSame('Audit Trail Customer', $contactCreated->properties['customer']);
        $this->assertSame('Jane Buyer <jane.buyer@example.test>', $contactCreated->properties['new']['contact']);
        $this->assertSame('jane.buyer@example.test', $contactCreated->properties['new']['email']);

        $noteResponse = $this->actingAs($admin)->postJson(route('marketing.notes.store', $customer), [
            'contact_id' => $contactId,
            'subject' => 'Overhaul forecast',
            'note' => 'Discussed overhaul forecast and pricing.',
            'interaction_at' => '12/may/2026',
            'follow_up_at' => '15/may/2026',
            'follow_up_status' => CustomerInteractionNote::STATUS_OPEN,
        ]);

        $noteResponse->assertCreated()
            ->assertJsonPath('note.subject', 'Overhaul forecast')
            ->assertJsonPath('note.note', 'Discussed overhaul forecast and pricing.');
        $noteId = (int) $noteResponse->json('note.id');

        $this->assertDatabaseHas('customer_interaction_notes', [
            'id' => $noteId,
            'subject' => 'Overhaul forecast',
        ]);

        $noteCreated = Activity::query()
            ->where('log_name', 'marketing')
            ->where('description', 'Marketing note created')
            ->latest('id')
            ->first();

        $this->assertNotNull($noteCreated);
        $this->assertSame($admin->id, $noteCreated->causer_id);
        $this->assertSame('Audit Trail Customer', $noteCreated->properties['customer']);
        $this->assertSame('Overhaul forecast', $noteCreated->properties['new']['subject line']);
        $this->assertSame('Discussed overhaul forecast and pricing.', $noteCreated->properties['new']['note']);
        $this->assertSame('Jane Buyer <jane.buyer@example.test>', $noteCreated->properties['new']['contact']);

        $this->actingAs($admin)
            ->deleteJson(route('marketing.notes.destroy', $noteId))
            ->assertOk()
            ->assertJsonPath('ok', true);

        $this->assertDatabaseMissing('customer_interaction_notes', ['id' => $noteId]);

        $noteDeleted = Activity::query()
            ->where('log_name', 'marketing')
            ->where('description', 'Marketing note deleted')
            ->latest('id')
            ->first();

        $this->assertNotNull($noteDeleted);
        $this->assertSame($admin->id, $noteDeleted->causer_id);
        $this->assertSame('Audit Trail Customer', $noteDeleted->properties['customer']);
        $this->assertSame('Overhaul forecast', $noteDeleted->properties['old']['subject line']);
        $this->assertSame('Discussed overhaul forecast and pricing.', $noteDeleted->properties['old']['note']);

        $this->actingAs($admin)
            ->deleteJson(route('marketing.contacts.destroy', $contactId))
            ->assertOk()
            ->assertJsonPath('ok', true);

        $this->assertDatabaseMissing('customer_contacts', ['id' => $contactId]);

        $contactDeleted = Activity::query()
            ->where('log_name', 'marketing')
            ->where('description', 'Marketing contact deleted')
            ->latest('id')
            ->first();

        $this->assertNotNull($contactDeleted);
        $this->assertSame($admin->id, $contactDeleted->causer_id);
        $this->assertSame('Audit Trail Customer', $contactDeleted->properties['customer']);
        $this->assertSame('Jane Buyer <jane.buyer@example.test>', $contactDeleted->properties['old']['contact']);
        $this->assertSame('jane.buyer@example.test', $contactDeleted->properties['old']['email']);
    }

    public function test_marketing_contacts_store_update_and_sort_by_contact_type(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $this->grantMarketingAccess($admin);

        $customer = $this->createCustomer(['name' => 'Contact Type Customer']);
        $other = CustomerContact::query()->create([
            'customer_id' => $customer->id,
            'first_name' => 'Other',
            'contact_type' => 'Other',
        ]);
        CustomerContact::query()->create([
            'customer_id' => $customer->id,
            'first_name' => 'Invoice',
            'contact_type' => 'Invoices',
        ]);

        $storeResponse = $this->actingAs($admin)->postJson(route('marketing.contacts.store', $customer), [
            'first_name' => 'Estimate',
            'last_name' => 'Lead',
            'position' => 'Purchasing',
            'email' => 'estimate@example.test',
            'email_2' => 'estimate.alt@example.test',
            'phone' => '416 555 1000',
            'cell_phone' => '647 555 1000',
            'contact_type' => 'WO Estimates',
        ]);

        $storeResponse->assertCreated()
            ->assertJsonPath('contact.email_2', 'estimate.alt@example.test')
            ->assertJsonPath('contact.cell_phone', '647 555 1000')
            ->assertJsonPath('contact.contact_type', 'WO Estimates');

        $this->assertSame(
            ['WO Estimates', 'Invoices', 'Other'],
            array_column($storeResponse->json('customer.contacts'), 'contact_type')
        );

        $updateResponse = $this->actingAs($admin)->patchJson(route('marketing.contacts.update', $other), [
            'first_name' => 'Estimate Invoice',
            'contact_type' => 'WO Estimates/ Invoices',
        ]);

        $updateResponse->assertOk()
            ->assertJsonPath('contact.first_name', 'Estimate Invoice')
            ->assertJsonPath('contact.contact_type', 'WO Estimates/ Invoices');

        $this->assertDatabaseHas('customer_contacts', [
            'id' => $other->id,
            'first_name' => 'Estimate Invoice',
            'contact_type' => 'WO Estimates/ Invoices',
        ]);

        $this->assertSame(
            ['WO Estimates', 'WO Estimates/ Invoices', 'Invoices'],
            array_column($updateResponse->json('customer.contacts'), 'contact_type')
        );
    }

    public function test_marketing_contact_primary_flag_can_be_moved_to_another_contact(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $this->grantMarketingAccess($admin);

        $customer = $this->createCustomer(['name' => 'Primary Contact Customer']);
        $currentPrimary = CustomerContact::query()->create([
            'customer_id' => $customer->id,
            'first_name' => 'Current',
            'is_primary' => true,
        ]);
        $nextPrimary = CustomerContact::query()->create([
            'customer_id' => $customer->id,
            'first_name' => 'Next',
            'is_primary' => false,
        ]);

        $response = $this->actingAs($admin)->patchJson(route('marketing.contacts.update', $nextPrimary), [
            'is_primary' => true,
        ]);

        $response->assertOk()
            ->assertJsonPath('contact.id', $nextPrimary->id)
            ->assertJsonPath('contact.is_primary', true);

        $this->assertDatabaseHas('customer_contacts', [
            'id' => $nextPrimary->id,
            'is_primary' => true,
        ]);
        $this->assertDatabaseHas('customer_contacts', [
            'id' => $currentPrimary->id,
            'is_primary' => false,
        ]);
        $this->assertSame(
            $nextPrimary->id,
            $response->json('customer.primary_contact.id')
        );
        $this->assertSame(
            [$currentPrimary->id, $nextPrimary->id],
            array_column($response->json('customer.contacts'), 'id')
        );
    }

    public function test_marketing_note_follow_up_command_sends_due_notifications(): void
    {
        Notification::fake();

        $admin = $this->createUserWithRole('Admin');
        $author = $this->createUserWithRole('Manager', ['name' => 'Note Author']);
        $otherManager = $this->createUserWithRole('Manager', ['name' => 'Other Manager']);
        $sales = $this->createUserWithRole('Sales');
        $customer = $this->createCustomer(['name' => 'Jazz Aviation LP']);

        $this->grantMarketingAccess($admin);
        $this->grantMarketingAccess($author);

        $note = CustomerInteractionNote::query()->create([
            'customer_id' => $customer->id,
            'user_id' => $author->id,
            'note' => 'Call about ERJ units.',
            'interaction_at' => now()->subDay()->toDateString(),
            'follow_up_at' => now()->toDateString(),
            'follow_up_status' => CustomerInteractionNote::STATUS_OPEN,
        ]);

        $this->artisan('marketing:send-follow-ups')->assertExitCode(0);

        Notification::assertSentTo($admin, NewMessageNotification::class);
        Notification::assertSentTo($author, NewMessageNotification::class);
        Notification::assertNotSentTo($otherManager, NewMessageNotification::class);
        Notification::assertNotSentTo($sales, NewMessageNotification::class);

        $this->assertNotNull($note->fresh()->reminder_sent_at);
    }

    private function grantMarketingAccess(User $user): void
    {
        UserFeatureAccess::query()->firstOrCreate([
            'feature_key' => 'marketing',
            'user_id' => $user->id,
        ]);
    }
}
