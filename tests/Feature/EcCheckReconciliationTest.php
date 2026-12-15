<?php

namespace Tests\Feature;

use App\Models\EcRegisterEntry;
use App\Models\ProcessName;
use App\Models\ProjectSetting;
use App\Models\Tdr;
use App\Models\TdrProcess;
use App\Models\Workorder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\BuildsDomainData;
use Tests\TestCase;

class EcCheckReconciliationTest extends TestCase
{
    use BuildsDomainData;
    use DatabaseTransactions;

    public function test_system_admin_can_hide_check_ec_in_the_menu_without_disabling_its_pages(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $staff = $this->createUserWithRole('Team Leader', ['ec_access' => true]);
        $settingUrl = route('admin.access.ec-menu.update');
        $accessUrl = route('admin.access.index');
        $registerUrl = route('ec.register.index');
        $this->actingAs($admin);

        $accessPage = $this->get($accessUrl)->assertOk();
        $document = new \DOMDocument();
        @$document->loadHTML($accessPage->getContent());
        $xpath = new \DOMXPath($document);
        $checkbox = $xpath->query('//*[@data-access-panel="ec"]//input[@id="show-check-ec-in-menu"]')->item(0);
        $this->assertNotNull($checkbox);
        $this->assertTrue($checkbox->hasAttribute('checked'));
        $this->assertSame(1, $xpath->query('//*[@data-access-panel="ec"]/form[.//input[@id="show-check-ec-in-menu"]]/following-sibling::*[1]//h3[normalize-space()="Allowed users"]')->length);
        $this->put($settingUrl, ['show' => '0'])->assertRedirect($accessUrl)->assertSessionHas('active_access_feature', 'ec');
        $this->assertFalse(ProjectSetting::showsCheckEcInMenu());

        $this->flushSession();
        $this->actingAs($staff);
        $this->get($registerUrl)->assertOk()->assertDontSee('aria-label="Check EC"', false);
        $this->get(route('ec.check.index', ['source' => 'excel']))->assertOk()->assertSee('Compare with Excel');
        $this->putJson($settingUrl, ['show' => '1'])->assertForbidden();
        $this->assertFalse(ProjectSetting::showsCheckEcInMenu());

        $this->flushSession();
        $this->actingAs($admin);
        $this->put($settingUrl, ['show' => '1'])->assertRedirect($accessUrl);
        $this->assertTrue(ProjectSetting::showsCheckEcInMenu());

        $this->flushSession();
        $this->actingAs($staff);
        $this->get($registerUrl)->assertOk()->assertSee('aria-label="Check EC"', false);
    }

    public function test_ec_menu_distinguishes_current_page_and_rows_needing_review(): void
    {
        $this->actingAs($this->createUserWithRole('Team Leader', ['ec_access' => true]));
        $registerUrl = route('ec.register.index');
        $checkUrl = route('ec.check.index');

        $this->assertStringContainsString('ec-menu-idle', $this->menuLinkClasses($registerUrl, 'Check EC'));
        $excel = $checkUrl.'?source=excel';
        $this->assertStringContainsString('active', $this->menuLinkClasses($excel, 'Check EC'));
        $this->assertStringContainsString('ec-menu-idle', $this->menuLinkClasses($excel, 'EC — Form #120'));

        $order = $this->createWorkorder();
        $part = $this->part($order);
        $step = $this->process($part, 'EC', true);
        $this->assertStringNotContainsString('ec-menu-idle', $this->menuLinkClasses($registerUrl, 'Check EC'));

        $entry = $this->record($order, $part, ['form_line' => 12]);
        $this->assertStringNotContainsString('ec-menu-idle', $this->menuLinkClasses($registerUrl, 'Check EC'));

        $entry->update(['tdr_process_id' => $step->id]);
        $this->assertStringContainsString('ec-menu-idle', $this->menuLinkClasses($registerUrl, 'Check EC'));

        $entry->delete();
        $this->assertStringNotContainsString('ec-menu-idle', $this->menuLinkClasses($registerUrl, 'Check EC'));
    }

    public function test_creates_selected_drafts_for_distinct_tdr_requests_and_rejects_repeat_actions(): void
    {
        $this->actingAs($this->createUserWithRole('Team Leader', ['ec_access' => true]));
        $order = $this->createWorkorder();
        $tdr = $this->part($order);
        $machining = $this->process($tdr, 'Machining (EC)');
        $companion = $this->process($tdr, 'EC');
        $standalone = $this->process($tdr, 'EC', true);
        $this->get(route('ec.check.index'))->assertOk()->assertSee('Review selected')->assertSee('Create Draft');

        $actions = [
            ['action' => 'create', 'process_id' => $companion->id],
            ['action' => 'create', 'process_id' => $standalone->id],
        ];
        $this->post(route('ec.check.apply'), ['actions' => json_encode($actions)])
            ->assertRedirect(route('ec.check.index'))->assertSessionHas('ec_check_applied');

        $records = EcRegisterEntry::query()->whereBelongsTo($order)->orderBy('id')->get();
        $this->assertSame([$companion->id, $standalone->id], $records->pluck('tdr_process_id')->all());
        $this->assertFalse($records->contains('tdr_process_id', $machining->id));
        foreach ($records as $record) {
            $this->assertSame('draft', $record->status);
            $this->assertSame($tdr->component->part_number, $record->affected_part_number);
            $this->assertNull($record->sent_on);
            $this->assertNull($record->issue_date);
        }
        $this->postJson(route('ec.check.apply'), compact('actions'))->assertUnprocessable()->assertJsonValidationErrors('actions');
        $this->assertSame(2, EcRegisterEntry::query()->whereBelongsTo($order)->count());
    }

    public function test_restores_the_original_card_with_pdf_history_and_its_former_tdr_link(): void
    {
        Storage::fake('private');
        $user = $this->createUserWithRole('Team Leader', ['ec_access' => true]);
        $this->actingAs($user);
        $order = $this->createWorkorder();
        $part = $this->part($order);
        $step = $this->process($part, 'EC', true);
        $entry = $this->record($order, $part, ['tdr_process_id' => $step->id, 'form_line' => 12,
            'status' => 'approved', 'sent_on' => '2026-12-01', 'issue_date' => '2026-12-02', 'approval_number' => 'EC-RESTORE']);
        $entry->recordEvent('Created', [], $user);
        $this->postJson(route('ec.register.upload', $entry), [
            'direction' => 'received',
            'pdf' => UploadedFile::fake()->createWithContent('response.pdf', "%PDF-1.4\n% response\n"),
        ])->assertOk();
        $pdfId = $entry->documents()->sole()->id;
        $this->deleteJson(route('ec.register.destroy', $entry), ['version' => $entry->version])->assertNoContent();
        $deleted = EcRegisterEntry::withTrashed()->findOrFail($entry->id);
        $this->assertNull($deleted->tdr_process_id);
        $this->record($order, $this->part($order), ['form_line' => 12]);
        $this->get(route('ec.check.index'))->assertOk()->assertSee('Previously removed')->assertSee('EC-RESTORE')
            ->assertSee('Restore record');

        $this->postJson(route('ec.check.apply'), ['actions' => [[
            'action' => 'restore', 'entry_id' => $entry->id, 'version' => $deleted->version,
        ]]])->assertRedirect(route('ec.check.index'));

        $restored = $entry->fresh();
        $this->assertSame($entry->id, $restored->id);
        $this->assertSame($step->id, $restored->tdr_process_id);
        $this->assertNotSame(12, $restored->form_line);
        $this->assertSame('approved', $restored->status);
        $this->assertSame('EC-RESTORE', $restored->approval_number);
        $this->assertSame('2026-12-02', $restored->issue_date->toDateString());
        $this->assertSame($pdfId, $restored->documents()->sole()->id);
        $this->assertSame(['Created', 'PDF attached', 'Deleted', 'Restored'], $restored->events()->oldest('id')->pluck('action')->all());
        $this->get(route('ec.register.edit', $restored))->assertOk()->assertSee('Restored')->assertSee('EC-RESTORE');
    }

    public function test_a_conflicting_restore_rolls_back_the_batch_and_requires_ec_access(): void
    {
        $this->actingAs($this->createUserWithRole('Team Leader', ['ec_access' => true]));
        $order = $this->createWorkorder();
        $part = $this->part($order);
        $step = $this->process($part, 'EC', true);
        $old = $this->record($order, $part, ['tdr_process_id' => $step->id, 'form_line' => 10]);
        $this->deleteJson(route('ec.register.destroy', $old), ['version' => $old->version])->assertNoContent();
        $this->record($order, $part, ['tdr_process_id' => $step->id, 'form_line' => 11]);
        $missingOrder = $this->createWorkorder();
        $missing = $this->process($this->part($missingOrder), 'EC', true);
        $actions = [
            ['action' => 'create', 'process_id' => $missing->id],
            ['action' => 'restore', 'entry_id' => $old->id, 'version' => 2],
        ];
        $this->postJson(route('ec.check.apply'), compact('actions'))->assertUnprocessable()->assertJsonValidationErrors('actions');
        $this->assertSoftDeleted($old);
        $this->assertSame(0, EcRegisterEntry::query()->whereBelongsTo($missingOrder)->count());

        $this->flushSession();
        $this->actingAs($this->createUserWithRole('Team Leader'));
        $this->postJson(route('ec.check.apply'), compact('actions'))->assertForbidden();
    }

    public function test_links_an_unassigned_card_without_creating_a_second_record(): void
    {
        $this->actingAs($this->createUserWithRole('Team Leader', ['ec_access' => true]));
        $order = $this->createWorkorder();
        $part = $this->part($order);
        $step = $this->process($part, 'EC', true);
        $existing = $this->record($order, $part, ['form_line' => 10, 'workorder_id' => null, 'approval_number' => 'EC-LINK']);
        $actions = [[
            'action' => 'link', 'process_id' => $step->id, 'entry_id' => $existing->id, 'version' => $existing->version,
        ]];

        $this->postJson(route('ec.check.apply'), compact('actions'))->assertRedirect(route('ec.check.index'));
        $linked = EcRegisterEntry::query()->whereBelongsTo($order)->sole();
        $this->assertSame($existing->id, $linked->id);
        $this->assertSame($step->id, $linked->tdr_process_id);
        $this->assertSame('EC-LINK', $linked->approval_number);
    }

    private function part(Workorder $order): Tdr
    {
        return Tdr::create([
            'workorder_id' => $order->id,
            'component_id' => $this->createComponent($order->unit->manual)->id,
        ]);
    }

    private function menuLinkClasses(string $url, string $label): string
    {
        $html = $this->get($url)->assertOk()->getContent();
        $document = new \DOMDocument();
        @$document->loadHTML('<?xml encoding="UTF-8">'.$html);
        $link = (new \DOMXPath($document))->query('//a[@aria-label="'.$label.'"]')->item(0);
        $this->assertNotNull($link);
        $this->assertNotEmpty($link->getAttribute('href'));
        $this->assertFalse($link->hasAttribute('aria-disabled'));

        return $link->getAttribute('class');
    }

    private function process(Tdr $tdr, string $identity, bool $standalone = false): TdrProcess
    {
        $name = ProcessName::firstOrCreate(['name' => $identity], ['process_sheet_name' => 'MACHINING', 'form_number' => 'QA']);

        return TdrProcess::withoutEvents(fn () => TdrProcess::create([
            'tdrs_id' => $tdr->id, 'process_names_id' => $name->id, 'standalone_ec_only' => $standalone,
        ]));
    }

    private function record(Workorder $order, Tdr $tdr, array $values): EcRegisterEntry
    {
        return EcRegisterEntry::create($values + [
            'workorder_id' => $order->id, 'workorder_number' => 'W '.$order->number,
            'affected_part_number' => $tdr->component->part_number, 'description' => $tdr->component->name,
            'type' => 'CONC', 'status' => 'draft', 'version' => 1,
        ]);
    }
}
