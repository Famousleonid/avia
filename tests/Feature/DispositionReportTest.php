<?php

namespace Tests\Feature;

use App\Models\Builder;
use App\Models\Code;
use App\Models\Condition;
use App\Models\Necessary;
use App\Models\ProjectSetting;
use App\Models\WorkorderDispositionReport;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\BuildsDomainData;
use Tests\TestCase;

class DispositionReportTest extends TestCase
{
    use BuildsDomainData;
    use DatabaseTransactions;

    public function test_registered_workorder_saves_a_report_and_generates_pdf_and_xls_on_demand(): void
    {
        Storage::fake('local');
        $manager = $this->createUserWithRole('Manager');
        ProjectSetting::updateOrCreate(['key' => 'access.disposition_report'], ['value' => ['role_ids' => [(int) $manager->role_id]]]);
        $workorder = $this->createWorkorder(['user_id' => $manager->id, 'description' => 'Shock Strut']);
        $other = $this->createWorkorder(['user_id' => $manager->id]);
        $photo = $workorder->addMedia(UploadedFile::fake()->image('pin.jpg', 720, 510))->toMediaCollection('damages');
        $foreignPhoto = $other->addMedia(UploadedFile::fake()->image('other.jpg', 400, 320))->toMediaCollection('received');
        $draft = WorkorderDispositionReport::initialDraft($workorder);
        $draft['sections']['receiving']['text_height'] = 240;
        $draft['sections']['disassembly']['findings'] = [[
            'text' => 'Pin RH. Review required.',
            'photos' => [null, ['media_id' => $photo->id, 'arrows' => [['x1' => 20, 'y1' => 30, 'x2' => 50, 'y2' => 60]]]],
        ]];
        $saveUrl = route('disposition-report.save', $workorder);
        $pdfUrl = route('disposition-report.pdf', $workorder);

        $this->actingAs($manager)->get(route('disposition-report.show', $workorder))
            ->assertOk()->assertSee('Disposition Report')->assertSee('Shock Strut');
        $this->get(route('disposition-report.show', $other))->assertOk()
            ->assertSee('Aviatechnik Work Order # W'.$other->number)
            ->assertSee('Condition on receipt:')->assertSee('Disassembly inspection:')
            ->assertSee('Dimensional inspection:')->assertSee('Replacement parts:')
            ->assertDontSee('Pin RH. Review required.');

        $invalid = $draft;
        $invalid['sections']['disassembly']['findings'][0]['photos'][1]['media_id'] = $foreignPhoto->id;
        $this->putJson($saveUrl, ['revision' => 0, 'draft' => $invalid])->assertUnprocessable();
        $this->postJson(route('disposition-report.preview', $workorder), ['draft' => $invalid])->assertUnprocessable();
        $tooTall = $draft;
        $tooTall['sections']['receiving']['text_height'] = WorkorderDispositionReport::MAX_TEXT_HEIGHT + 1;
        $this->putJson($saveUrl, ['revision' => 0, 'draft' => $tooTall])->assertUnprocessable();
        $preview = $this->postJson(route('disposition-report.preview', $workorder), ['draft' => $draft])
            ->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $preview->getContent());
        $this->assertDatabaseMissing('workorder_disposition_reports', ['workorder_id' => $workorder->id]);

        $this->putJson($saveUrl, ['revision' => 0, 'draft' => $draft])->assertOk()->assertJsonPath('revision', 1);
        $this->assertSame(240, WorkorderDispositionReport::findOrFail($workorder->id)->draft['sections']['receiving']['text_height']);
        $this->putJson($saveUrl, ['revision' => 1, 'draft' => $draft])->assertOk()->assertJsonPath('revision', 1);
        $this->putJson($saveUrl, ['revision' => 0, 'draft' => $draft])->assertConflict();
        $this->get(route('disposition-report.show', $workorder))->assertOk()
            ->assertSee('Report saved')->assertSee('Pin RH. Review required.');

        $pdfName = 'W'.$workorder->number.'-Disposition-Report.pdf';
        $pdf = $this->postJson($pdfUrl, ['revision' => 1])->assertOk()->assertDownload($pdfName)
            ->assertHeader('Content-Type', 'application/pdf')->getContent();
        $this->assertStringStartsWith('%PDF-', $pdf);
        $this->postJson($pdfUrl, ['revision' => 1])->assertOk()->assertDownload($pdfName);

        $xlsUrl = route('disposition-report.xls', $workorder);
        $xlsName = 'W'.$workorder->number.'-Disposition-Report.xls';
        $xls = $this->postJson($xlsUrl, ['revision' => 1])->assertOk()->assertDownload($xlsName)
            ->assertHeader('Content-Type', 'application/vnd.ms-excel')->getContent();
        $this->assertStringStartsWith(hex2bin('D0CF11E0A1B11AE1'), $xls);
        $this->postJson($xlsUrl, ['revision' => 1])->assertOk()->assertDownload($xlsName);
        $this->assertSame([], Storage::disk('local')->allFiles('disposition-reports'));
        foreach (['workorder_disposition_pdfs', 'workorder_disposition_xls'] as $table) {
            $this->assertDatabaseMissing($table, ['workorder_id' => $workorder->id]);
        }
        $path = tempnam(sys_get_temp_dir(), 'disposition-xls-test-');
        try {
            file_put_contents($path, $xls);
            $sheet = IOFactory::createReader('Xls')->load($path)->getActiveSheet();
        } finally {
            unlink($path);
        }
        $this->assertSame('Disposition of the Shock Strut', $sheet->getCell('A1')->getValue());
        $this->assertStringContainsString('Pin RH. Review required. Pic. #1.', implode("\n", array_column($sheet->toArray(), 0)));
        $receivingRow = collect($sheet->toArray())->search(fn ($row) => str_contains((string) $row[0], 'Condition on receipt:'));
        $this->assertGreaterThanOrEqual(180, $sheet->getRowDimension($receivingRow + 1)->getRowHeight());
        $this->assertCount(1, $sheet->getDrawingCollection());
        $this->get(route('disposition-report.show', $workorder))->assertOk()
            ->assertDontSee('id="dispositionDownload"', false)
            ->assertDontSee('id="dispositionDownloadXls"', false)
            ->assertDontSee('Saved files')
            ->assertSee('Save PDF')->assertSee('Save XLS');
        $this->getJson(route('workorders.pdfs', $workorder))->assertOk()
            ->assertJsonMissing(['download_url' => $pdfUrl])->assertJsonMissing(['download_url' => $xlsUrl]);
        $this->get(route('workorders.status.disposition', ['workorder' => $workorder->id]))->assertOk()
            ->assertSee('Report saved')->assertDontSee('PDF saved')->assertDontSee('XLS saved');

        $draft['sections']['fits']['text'] = 'Updated fit notes.';
        $this->putJson($saveUrl, ['revision' => 1, 'draft' => $draft])->assertOk()->assertJsonPath('revision', 2);
        $this->postJson($pdfUrl, ['revision' => 1])->assertConflict();
        $this->postJson($pdfUrl, ['revision' => 2])->assertOk()->assertDownload($pdfName);
    }

    public function test_new_draft_populates_mfr_cmm_and_classifies_tdr_rows(): void
    {
        $manager = $this->createUserWithRole('Manager');
        ProjectSetting::updateOrCreate(['key' => 'access.disposition_report'], ['value' => ['role_ids' => [(int) $manager->role_id]]]);
        $manufacturer = Builder::create(['name' => 'Test Aircraft Components']);
        $manual = $this->createManual(['number' => '32-21-02', 'builders_id' => $manufacturer->id]);
        $workorder = $this->createWorkorder(['unit_id' => $this->createUnit(['manual_id' => $manual->id])->id]);
        $missing = Code::firstOrCreate(['name' => Code::NAME_MISSING], ['code' => 'M']);
        $damage = Code::firstOrCreate(['name' => 'Damage'], ['code' => 'D']);
        $corroded = Code::firstOrCreate(['name' => 'Corroded'], ['code' => 'C']);
        $worn = Condition::create(['name' => 'Worn', 'unit' => false]);
        $order = Necessary::firstOrCreate(['name' => 'Order New']);
        $pin = $this->createComponent($manual, ['name' => 'Pin, RA, ATT', 'part_number' => 'PIN-1']);
        $washer = $this->createComponent($manual, ['name' => 'Washer', 'part_number' => 'WASHER-1']);
        $tube = $this->createComponent($manual, ['name' => 'Tube', 'part_number' => 'TUBE-1']);
        $spring = $this->createComponent($manual, ['name' => 'Spring', 'part_number' => 'SPRING-1']);
        foreach ([$missing, $missing] as $code) {
            $workorder->tdrs()->create(['component_id' => $pin->id, 'codes_id' => $code->id, 'qty' => 1, 'use_tdr' => false]);
        }
        $workorder->tdrs()->create(['component_id' => $tube->id, 'codes_id' => $damage->id, 'use_tdr' => true, 'description' => 'Dent at flange.']);
        $workorder->tdrs()->create(['component_id' => $washer->id, 'codes_id' => $corroded->id, 'use_tdr' => true, 'necessaries_id' => $order->id]);
        $workorder->tdrs()->create(['component_id' => $spring->id, 'codes_id' => $damage->id, 'conditions_id' => $worn->id, 'use_tdr' => true]);

        $sections = WorkorderDispositionReport::initialDraft($workorder)['sections'];
        $this->assertStringContainsString('Manufacturer: Test Aircraft Components', $sections['introduction']['text']);
        $this->assertStringContainsString('Component Maintenance Manual: 32-21-02', $sections['introduction']['text']);
        $this->assertStringContainsString("Missing parts:\n- Pin, RA, ATT (qty 2), P/N PIN-1.", $sections['receiving']['text']);
        $this->assertStringContainsString('P/N TUBE-1. Damage. Dent at flange.', $sections['disassembly']['text']);
        $this->assertStringContainsString('P/N WASHER-1. Corroded. Order New.', $sections['disassembly']['text']);
        $this->assertStringNotContainsString('SPRING-1', $sections['disassembly']['text']);
        $this->assertStringNotContainsString('PIN-1', $sections['disassembly']['text']);
        $this->assertStringContainsString('P/N SPRING-1. Worn.', $sections['fits']['text']);
        $this->actingAs($manager)->get(route('disposition-report.show', $workorder))
            ->assertOk()->assertSee('Save Report')->assertViewHas('draft', fn (array $report) => $report['sections'] === $sections)
            ->assertDontSee('Use WO / TDR data')->assertDontSee('dispositionRefreshPictures');
        $this->assertDatabaseMissing('workorder_disposition_reports', ['workorder_id' => $workorder->id]);
    }

    public function test_layout_uses_the_available_space_and_continues_the_same_photo_on_the_next_page(): void
    {
        Storage::fake('local');
        $manager = $this->createUserWithRole('Manager');
        ProjectSetting::updateOrCreate(['key' => 'access.disposition_report'], ['value' => ['role_ids' => [(int) $manager->role_id]]]);
        $workorder = $this->createWorkorder(['user_id' => $manager->id, 'description' => 'Shock Strut']);
        $photo = $workorder->addMedia(UploadedFile::fake()->image('wide.jpg', 720, 510))->toMediaCollection('received');
        $draft = WorkorderDispositionReport::initialDraft($workorder);
        $draft['sections']['introduction']['text'] = "Component information\nManufacturer\nMaintenance Manual";
        $draft['sections']['receiving']['text'] = "Condition on receipt\nMissing parts";
        $draft['sections']['receiving']['findings'] = [[
            'text' => 'Receiving inspection finding.',
            'photos' => [null, ['media_id' => $photo->id, 'arrows' => []]],
        ]];
        $draft['sections']['receiving']['text_height'] = 204;
        $url = route('disposition-report.layout', $workorder);
        $this->actingAs($manager);

        $fit = $this->postJson($url, ['draft' => $draft])->assertOk()
            ->assertJsonPath('width', 612)->assertJsonPath('height', 792)
            ->json('blocks.receiving-finding-0-photos');
        $this->assertSame([1], array_column($fit, 'page'));

        $draft['sections']['receiving']['text_height'] = 625;
        $split = $this->postJson($url, ['draft' => $draft])->assertOk()->json('blocks.receiving-finding-0-photos');
        $this->assertSame([1, 2], array_column($split, 'page'));
        $this->assertSame(0, $split[0]['offset']);
        $this->assertGreaterThan(0, $split[0]['height']);
        $this->assertLessThanOrEqual(747.01, $split[0]['y'] + $split[0]['height']);
        $this->assertEqualsWithDelta(60, $split[1]['y'], .01);
        $this->assertEqualsWithDelta($split[0]['height'], $split[1]['offset'], .01);
        $this->assertEqualsWithDelta($split[0]['photos'][1]['height'], array_sum(array_column($split, 'height')), .01);
        $this->assertDatabaseMissing('workorder_disposition_reports', ['workorder_id' => $workorder->id]);

        $draft['sections']['receiving']['text'] .= "\n\n";
        $this->putJson(route('disposition-report.save', $workorder), ['revision' => 0, 'draft' => $draft])->assertOk();
        $this->assertSame(
            $draft['sections']['receiving']['text'],
            WorkorderDispositionReport::findOrFail($workorder->id)->draft['sections']['receiving']['text'],
        );

        $photoKey = 'receiving-finding-0-photos';
        $pages = [
            [
                ['key' => 'header', 'y' => 24],
                ['key' => $photoKey, 'y' => 680, 'from' => 0, 'to' => 60],
            ],
            [
                ['key' => $photoKey, 'y' => 60, 'from' => 60, 'to' => $fit[0]['photos'][1]['height']],
                ['key' => 'signature', 'y' => 220],
            ],
        ];
        $preview = $this->postJson(route('disposition-report.preview', $workorder), compact('draft', 'pages'))
            ->assertOk()->getContent();
        $export = $this->postJson(route('disposition-report.pdf', $workorder), ['revision' => 1, 'pages' => $pages])
            ->assertOk()->getContent();
        $this->assertStringContainsString('/Count 2', $preview);
        $this->assertStringContainsString('/Count 2', $export);
    }

    public function test_access_uses_configured_roles_and_individual_grants_for_everyone(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $manager = $this->createUserWithRole('Manager');
        $technician = $this->createUserWithRole('Technician');
        ProjectSetting::updateOrCreate(['key' => 'access.disposition_report'], ['value' => ['role_ids' => [(int) $admin->role_id, (int) $manager->role_id]]]);
        $workorder = $this->createWorkorder(['user_id' => $technician->id]);
        $reportUrl = route('disposition-report.show', $workorder);
        $rolesUrl = route('admin.access.roles.update', 'disposition_report');

        $this->actingAs($technician)->get($reportUrl)->assertForbidden();
        $this->putJson($reportUrl, [])->assertForbidden();
        $this->postJson(route('disposition-report.pdf', $workorder), [])->assertForbidden();
        $this->postJson(route('disposition-report.preview', $workorder), [])->assertForbidden();
        $this->postJson(route('disposition-report.layout', $workorder), [])->assertForbidden();
        $this->postJson(route('disposition-report.xls', $workorder), [])->assertForbidden();
        $this->put($rolesUrl, ['save_roles' => 1, 'role_ids' => [$technician->role_id]])->assertForbidden();

        $this->app['session']->flush();
        $this->actingAs($admin)->get($reportUrl)->assertOk();
        $this->get(route('admin.access.index'))->assertOk()->assertSee('Disposition Report')->assertSee('Allowed roles');
        $this->put($rolesUrl, ['save_roles' => 1, 'role_ids' => [$manager->role_id]])
            ->assertRedirect(route('admin.access.index'));
        $this->get($reportUrl)->assertForbidden();
        $this->get(route('admin.access.index'))->assertOk();
        $this->putJson($rolesUrl, ['save_roles' => 1, 'role_ids' => [9999999]])->assertUnprocessable();
        $this->assertSame([(int) $manager->role_id], ProjectSetting::featureRoleIds('access.disposition_report'));
        $this->post(route('admin.access.store'), [
            'feature_key' => 'disposition_report', 'user_ids' => [$technician->id, $admin->id],
        ])->assertRedirect(route('admin.access.index'));
        $this->get($reportUrl)->assertOk();
        $this->put($rolesUrl, ['save_roles' => 1])->assertRedirect(route('admin.access.index'));
        $this->assertSame([], ProjectSetting::featureRoleIds('access.disposition_report'));

        $this->app['session']->flush();
        $this->actingAs($manager)->get($reportUrl)->assertForbidden();

        $this->app['session']->flush();
        $this->actingAs($technician->fresh())->get($reportUrl)->assertOk();
    }
}
