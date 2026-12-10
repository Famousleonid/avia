<?php

namespace Tests\Feature;

use App\Models\ProjectSetting;
use App\Models\WorkorderDispositionReport;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\BuildsDomainData;
use Tests\TestCase;

class WorkorderReportsTest extends TestCase
{
    use BuildsDomainData, DatabaseTransactions;

    public function test_admin_can_find_estimates_and_select_any_registered_workorder_for_disposition(): void
    {
        $admin = $this->createUserWithRole('Admin', ['is_admin' => false]);
        ProjectSetting::updateOrCreate(['key' => 'access.disposition_report'], ['value' => ['role_ids' => [(int) $admin->role_id]]]);
        $pilot = $this->createWorkorder(['number' => 108067]);
        $other = $this->createWorkorder(['number' => 108241]);
        $draft = $this->createWorkorder(['number' => 108999, 'is_draft' => true]);
        $url = route('workorders.status.estimates');
        $this->get($url)->assertRedirect(route('login'));
        $response = $this->actingAs($admin)->get($url)->assertOk()
            ->assertSee(route('tdrs.work-estimate.edit', $pilot), false)
            ->assertSee(route('tdrs.work-estimate.edit', $other), false)
            ->assertDontSee(route('disposition-report.show', $pilot), false)
            ->assertDontSee(route('disposition-report.show', $other), false)
            ->assertDontSee('W'.$draft->number);
        $response->assertSeeInOrder(['>Unit History</a>', '>Estimate</a>', '>Disposition</a>'], false);
        $disposition = $this->get(route('workorders.status.disposition'))->assertOk()
            ->assertSee('Workorder number')->assertDontSee('data-report-rows', false)
            ->assertDontSee('No workorders found.')->assertDontSee('Load more');
        $this->getJson(route('workorders.status.disposition', ['rows' => 1, 'number' => 'W']))
            ->assertOk()->assertExactJson(['html' => '', 'next' => null]);
        $this->getJson(route('workorders.status.disposition', ['suggestions' => 1, 'number' => 'W']))
            ->assertOk()->assertExactJson([]);
        $this->getJson(route('workorders.status.disposition', ['suggestions' => 1, 'number' => 'W108']))
            ->assertOk()->assertJsonCount(2)->assertJsonPath('0.number', 'W108241')
            ->assertJsonPath('0.url', route('workorders.status.disposition', ['workorder' => $other->id]));
        $this->getJson(route('workorders.status.disposition', ['suggestions' => 1, 'number' => 'W108067']))
            ->assertOk()->assertJsonCount(1)->assertJsonPath('0.number', 'W108067');
        $this->get(route('workorders.status.disposition', ['number' => '1082']))->assertOk()
            ->assertSee('W108241')->assertDontSee('W108067')->assertDontSee('W'.$draft->number)
            ->assertSee(route('workorders.status.disposition', ['workorder' => $other->id]), false)
            ->assertDontSee(route('tdrs.work-estimate.edit', $pilot), false);
        $this->get(route('workorders.status.disposition', ['number' => 'W108241']))->assertOk()
            ->assertSee(route('disposition-report.show', $other), false)->assertSee('Create report')
            ->assertSee('No report')->assertDontSee('W108067');
        $this->get(route('workorders.status.disposition', ['workorder' => $draft->id]))->assertNotFound();
        $this->get(route('disposition-report.show', $other))->assertOk();
        $this->get(route('workorders.status.reports'))->assertRedirect($url);
        $this->get($url.'?number=W108241')->assertOk()->assertSee('W108241')->assertDontSee('W108067');
        $this->get($url.'?number=999998')->assertOk()->assertSee('No workorders found.');
        $this->getJson($url.'?number=invalid')->assertUnprocessable();
        $this->assertNull($pilot->fresh()->work_estimate);
        $this->assertDatabaseCount('workorder_disposition_reports', 0);
        // Optional real Blade fixture for browser layout verification.
        if (getenv('WO_REPORTS_QA_EXPORT')) {
            file_put_contents(base_path('codex-test-runtime/wo-reports-qa.html'), $response->getContent());
            file_put_contents(base_path('codex-test-runtime/wo-disposition-list-qa.html'), $disposition->getContent());
            file_put_contents(base_path('codex-test-runtime/wo-estimate-qa.html'), $this->get(route('tdrs.work-estimate.edit', $pilot))->getContent());
            file_put_contents(base_path('codex-test-runtime/wo-disposition-qa.html'), $this->get(route('disposition-report.show', $pilot))->getContent());
            file_put_contents(base_path('codex-test-runtime/wo-main-reports-qa.html'), $this->get(route('mains.show', $pilot))->getContent());
        }
    }

    public function test_disposition_only_user_keeps_access_without_receiving_estimate_permission(): void
    {
        $tech = $this->createUserWithRole('Technician');
        $pilot = $this->createWorkorder(['number' => 108067]);
        $other = $this->createWorkorder(['number' => 108241]);
        $url = route('workorders.status.disposition');
        $this->actingAs($tech)->get($url)->assertForbidden();
        ProjectSetting::updateOrCreate(['key' => 'access.disposition_report'], ['value' => ['role_ids' => [(int) $tech->role_id]]]);
        $this->get($url)->assertOk()->assertDontSee('data-report-rows', false);
        $this->get($url.'?number=108')->assertOk()->assertSee('W108067')->assertSee('W108241')
            ->assertDontSee('>Clear</a>', false)->assertSee('aria-label="Clear search"', false)
            ->assertDontSee(route('tdrs.work-estimate.edit', $pilot), false)
            ->assertSee(route('workorders.status.disposition', ['workorder' => $pilot->id]), false);
        $this->get(route('tdrs.work-estimate.edit', $pilot))->assertForbidden();
        $this->get(route('workorders.status.estimates'))->assertForbidden();
        $this->get(route('workorders.status.reports'))->assertRedirect($url);
        $this->get(route('disposition-report.show', $pilot))->assertOk()
            ->assertSee(route('workorders.status.disposition', ['number' => $pilot->number]), false);
        $this->get(route('disposition-report.show', $other))->assertOk();
        ProjectSetting::where('key', 'access.disposition_report')->update(['value' => ['role_ids' => []]]);
        $this->get($url)->assertForbidden();
    }

    public function test_disposition_list_matches_part_number_and_editor_only_shows_its_report(): void
    {
        $manager = $this->createUserWithRole('Manager');
        ProjectSetting::updateOrCreate(['key' => 'access.disposition_report'], ['value' => ['role_ids' => [(int) $manager->role_id]]]);
        $selected = $this->createWorkorder(['serial_number' => 'CURRENT']);
        $same = ['unit_id' => $selected->unit_id];
        $published = $this->createWorkorder($same + ['serial_number' => 'DIFFERENT-SERIAL']);
        $draft = $this->createWorkorder($same);
        $unreported = $this->createWorkorder($same);
        $other = $this->createWorkorder();
        $other->unit->update(['part_number' => $selected->unit->part_number]);
        $unrelated = $this->createWorkorder();
        $deleted = $this->createWorkorder($same);
        foreach ([$selected, $published, $draft, $other, $deleted] as $workorder) {
            WorkorderDispositionReport::create([
                'workorder_id' => $workorder->id, 'revision' => 1, 'draft' => WorkorderDispositionReport::initialDraft($workorder),
            ]);
        }
        $deleted->delete();
        DB::table('workorder_disposition_pdfs')->insert([
            'workorder_id' => $published->id, 'revision' => 1, 'path' => 'disposition-reports/test.pdf', 'size' => 12, 'created_at' => now(),
        ]);
        $draftLink = route('disposition-report.show', $draft);

        $response = $this->actingAs($manager)->get(route('workorders.status.disposition', ['workorder' => $selected->id]));
        $response->assertOk()->assertSee('Open report')->assertDontSee('PDF saved')->assertSee('Report saved')->assertSee('No report')
            ->assertSeeInOrder(['W'.$selected->number, 'W'.$other->number], false)
            ->assertSee('DIFFERENT-SERIAL')->assertSee($draftLink, false)
            ->assertSee(route('disposition-report.show', $unreported), false)
            ->assertDontSee(route('disposition-report.show', $unrelated), false)
            ->assertDontSee(route('disposition-report.show', $deleted), false);
        $editor = $this->get(route('disposition-report.show', $selected))->assertOk()
            ->assertDontSee('Previous Disposition Reports for this unit')
            ->assertDontSee('Saved files')->assertDontSee($draftLink, false);
        foreach ([$other, $unreported, $deleted] as $excluded) {
            $editor->assertDontSee(route('disposition-report.show', $excluded), false);
        }
        $editor->assertDontSee('href="'.route('disposition-report.show', $selected).'"', false);
    }

    public function test_disposition_cursor_loads_only_remaining_matching_workorders(): void
    {
        $manager = $this->createUserWithRole('Manager');
        ProjectSetting::updateOrCreate(['key' => 'access.disposition_report'], ['value' => ['role_ids' => [(int) $manager->role_id]]]);
        $selected = $this->createWorkorder();
        $same = $selected->only(['unit_id', 'user_id', 'customer_id', 'instruction_id']);
        $last = $this->createWorkorder($same);
        for ($i = 0; $i < 30; $i++) {
            $this->createWorkorder($same);
        }
        $unrelated = $this->createWorkorder();

        $first = $this->actingAs($manager)->get(route('workorders.status.disposition', ['workorder' => $selected->id]));
        $first->assertOk()->assertSee('Load more')->assertDontSee('W'.$last->number)->assertDontSee('W'.$unrelated->number);
        $next = $first->viewData('workorders')->nextPageUrl();
        $result = $this->getJson($next.'&rows=1')->assertOk()->assertJsonPath('next', null)->json('html');
        $this->assertStringContainsString('W'.$last->number, $result);
        $this->assertSame(1, substr_count($result, '<tr '));
    }
}
