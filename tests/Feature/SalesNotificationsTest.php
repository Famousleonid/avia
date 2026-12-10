<?php

namespace Tests\Feature;

use App\Models\ProjectSetting;
use App\Services\SalesNotificationFeed;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Mail;
use Tests\BuildsDomainData;
use Tests\TestCase;

class SalesNotificationsTest extends TestCase
{
    use BuildsDomainData;
    use DatabaseTransactions;

    public function test_sales_uploads_and_ten_day_reminders_publish_real_feed_items(): void
    {
        Mail::fake();
        $this->travelTo(Carbon::parse('2026-12-04 09:00', config('app.timezone')));
        $user = $this->createUserWithRole('Manager');
        $this->grantFeatureAccess($user, 'marketing');
        $late = $this->createWorkorder(['open_at' => '2026-11-24 23:30:00']);
        $recent = $this->createWorkorder(['open_at' => '2026-11-25 00:00:00']);
        ProjectSetting::query()->updateOrCreate(
            ['key' => ProjectSetting::MARKETING_WO_ESTIMATE_OPEN_REMINDER],
            ['value' => ['days' => 10, 'emails' => []]],
        );

        $this->actingAs($user);
        $this->get(route('marketing.index', ['tab' => 'notifications']))->assertOk()
            ->assertSee('aria-controls="salesNotifications"', false)
            ->assertSee('id="marketingWorkordersButton"', false)
            ->assertSee('Needs follow-up');
        foreach (['estimate', 'invoice', 'other'] as $category) {
            $this->postJson(route('marketing.workorders.files.store', $recent), [
                'category' => $category,
                'files' => [$this->makeUploadedFile($category.'.pdf', '%PDF-1.4 sales', 'application/pdf')],
            ])->assertCreated();
        }

        $url = route('marketing.notifications.index');
        $this->getJson($url.'?category=estimates')->assertOk()->assertJsonPath('count', 1)
            ->assertJsonPath('items.0.title', 'Estimate ready to send')
            ->assertJsonPath('items.0.url', route('marketing.index', [
                'tab' => 'all_workorders', 'wo' => $recent->number, 'files' => 1, 'file_category' => 'estimate',
            ]));
        $this->getJson($url.'?category=invoices')->assertOk()->assertJsonPath('count', 1);
        $this->artisan('marketing:send-wo-estimate-open-reminders', ['--dry-run' => true])->assertSuccessful();
        $this->getJson($url.'?category=follow-up')->assertJsonPath('count', 0);
        $this->artisan('marketing:send-wo-estimate-open-reminders')->assertSuccessful();
        $this->artisan('marketing:send-wo-estimate-open-reminders')->assertSuccessful();

        $this->getJson($url.'?category=follow-up')->assertOk()->assertJsonPath('count', 1)
            ->assertJsonPath('items.0.title', 'Estimate pending after 10 days')
            ->assertJsonPath('items.0.url', route('marketing.index', ['tab' => 'all_workorders', 'wo' => $late->number]));
        $this->assertDatabaseCount('sales_notifications', 3);
        $this->assertDatabaseCount('marketing_wo_estimate_open_reminders', 0);
        Mail::assertNothingSent();
    }

    public function test_sales_notice_state_is_personal_persistent_and_bounded_by_category(): void
    {
        $sales = $this->createUserWithRole('Manager');
        $recipient = $this->createUserWithRole('Manager');
        $outsider = $this->createUserWithRole('Technician');
        $this->grantFeatureAccess($sales, 'marketing');
        $this->grantFeatureAccess($recipient, 'marketing');
        $workorder = $this->createWorkorder();
        app(SalesNotificationFeed::class)->publishEstimateReminder($workorder, 10);

        $index = route('marketing.notifications.index', ['category' => 'urgent']);
        $send = route('marketing.notifications.urgent');
        $this->actingAs($outsider)->getJson($index)->assertForbidden();
        $this->postJson($send, ['subject' => 'Urgent', 'message' => 'Review it'])->assertForbidden();
        $this->flushSession();
        $this->actingAs($sales);
        for ($number = 1; $number <= 7; $number++) {
            $this->postJson($send, [
                'subject' => 'Urgent notice '.$number, 'message' => 'Review it.',
                'workorder_number' => $workorder->number,
            ])->assertCreated();
        }
        $feed = $this->getJson(route('marketing.notifications.index'))->assertOk()
            ->assertJsonPath('estimates.count', 0)
            ->assertJsonPath('invoices.count', 0)
            ->assertJsonPath('follow-up.count', 1)
            ->assertJsonPath('urgent.count', 7)
            ->assertJsonCount(7, 'urgent.items')
            ->assertJsonPath('urgent.items.0.title', 'Urgent notice 7')
            ->assertJsonPath('urgent.items.6.title', 'Urgent notice 1');
        $newest = $feed->json('urgent.through_id');
        $this->patchJson(route('marketing.notifications.read', $newest))->assertNoContent();
        $this->getJson($index)->assertJsonPath('items.0.viewed', true)->assertJsonPath('count', 7);

        $this->postJson($send, ['subject' => 'New during clear', 'message' => 'Review it.'])->assertCreated();
        $this->deleteJson(route('marketing.notifications.clear'), ['category' => 'urgent', 'through_id' => $newest])
            ->assertNoContent();
        $this->getJson($index)->assertJsonPath('count', 1)->assertJsonPath('items.0.title', 'New during clear');
        $this->getJson(route('marketing.notifications.index', ['category' => 'follow-up']))->assertJsonPath('count', 1);

        $this->flushSession();
        $this->actingAs($recipient)->getJson($index)->assertJsonPath('items.1.viewed', false)->assertJsonPath('count', 8);
        $this->deleteJson(route('marketing.notifications.destroy', $newest))->assertNoContent();
        $this->getJson($index)->assertJsonPath('count', 7);
    }
}
