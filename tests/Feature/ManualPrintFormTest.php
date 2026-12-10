<?php

namespace Tests\Feature;

use App\Services\ManualPrintForms;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\File;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\BuildsDomainData;
use Tests\TestCase;

class ManualPrintFormTest extends TestCase
{
    use BuildsDomainData, DatabaseTransactions;

    private string $root;
    private ManualPrintForms $forms;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = base_path('codex-test-runtime/manual-print-'.bin2hex(random_bytes(5)));
        File::ensureDirectoryExists($this->root);
        $this->forms = new ManualPrintForms($this->root.'/forms');
        $this->app->instance(ManualPrintForms::class, $this->forms);
        $book = new Spreadsheet();
        $book->getActiveSheet()->setTitle('Disassembly')->setCellValue('A1', 'Disassembly steps');
        $book->createSheet()->setTitle('Assembly')->setCellValue('A1', 'Assembly steps');
        (new Xlsx($book))->save($this->root.'/source.xlsx');
        $pdf = new \Dompdf\Dompdf();
        $pdf->loadHtml('<h1>Fixture print form</h1><table border="1"><tr><td>Original table</td></tr></table>');
        $pdf->render();
        file_put_contents($this->root.'/reviewed.pdf', $pdf->output());
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    private function install($manual, string $kind = 'disassembly'): array
    {
        $manifest = $this->forms->prepare($manual, $kind, $this->root.'/reviewed.pdf', $this->root.'/source.xlsx', ucfirst($kind));
        $this->forms->install($manual, $kind, $this->root.'/reviewed.pdf', $manifest);
        return $manifest;
    }

    public function test_form_requires_login_and_serves_unchanged_pdf_only_for_the_exact_primary_manual(): void
    {
        $wo = $this->createWorkorder();
        $other = $this->createManual();
        $this->install($other);
        $url = route('tdrs.manualPrintForm', [$wo, 'disassembly']);
        $this->get($url)->assertRedirect(route('login'));
        $this->actingAs($this->createUserWithRole('Technician'))->get($url)->assertOk()->assertSee('not available for this manual yet');
        $manual = $wo->unit->manuals;
        $manifest = $this->install($manual);
        $response = $this->get($url)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertSame($manifest['pdf_sha256'], hash_file('sha256', $response->baseResponse->getFile()->getPathname()));
        $this->get(route('tdrs.manualPrintForm', [$wo, 'assembly']))->assertOk()->assertSee('not available');
        $this->install($manual, 'assembly');
        $this->get(route('tdrs.manualPrintForm', [$wo, 'assembly']))->assertHeader('Content-Type', 'application/pdf');
        $manual->update(['lib' => (int) $manual->lib + 1]);
        $this->get($url)->assertOk()->assertSee('not available');
        $this->get(route('tdrs.manualPrintForm', [$wo, 'unknown']))->assertNotFound();
        $this->get(route('tdrs.manualPrintForm', [999999999, 'assembly']))->assertNotFound();
    }

    public function test_corrupt_or_cross_manual_manifest_never_returns_a_pdf(): void
    {
        $manual = $this->createManual();
        $manifest = $this->install($manual);
        $path = $this->forms->resolve($manual, 'disassembly');
        $this->assertNotNull($path);
        file_put_contents($path, 'corrupt');
        $this->assertNull($this->forms->resolve($manual, 'disassembly'));
        $this->install($manual);
        $manifest['manual_number'] = 'DIFFERENT';
        file_put_contents(dirname($path).'/current.json', json_encode($manifest));
        $this->assertNull($this->forms->resolve($manual, 'disassembly'));
        file_put_contents(dirname($path).'/current.json', '{invalid');
        $this->assertNull($this->forms->resolve($manual, 'disassembly'));
        $manifest['manual_number'] = (string) $manual->number;
        $manifest['pdf_sha256'] = ['invalid'];
        file_put_contents(dirname($path).'/current.json', json_encode($manifest));
        $this->assertNull($this->forms->resolve($manual, 'disassembly'));
    }

    public function test_import_is_dry_run_by_default_and_replacement_preserves_previous_pdf(): void
    {
        $manual = $this->createManual();
        $args = ['manual' => $manual->id, 'kind' => 'disassembly', 'pdf' => $this->root.'/reviewed.pdf',
            '--manual-number' => $manual->number, '--lib' => (string) $manual->lib,
            '--workbook' => $this->root.'/source.xlsx', '--sheet' => 'Disassembly'];
        $this->artisan('manual:import-print-form', $args)->assertSuccessful();
        $this->assertNull($this->forms->resolve($manual, 'disassembly'));
        $this->artisan('manual:import-print-form', $args + ['--apply' => true])->assertSuccessful();
        $oldPath = $this->forms->resolve($manual, 'disassembly');
        $this->artisan('manual:import-print-form', $args + ['--apply' => true])->assertSuccessful();
        file_put_contents($this->root.'/reviewed.pdf', "\n% reviewed revision\n", FILE_APPEND);
        $this->artisan('manual:import-print-form', $args + ['--apply' => true])->assertFailed();
        $this->assertSame($oldPath, $this->forms->resolve($manual, 'disassembly'));
        $this->artisan('manual:import-print-form', $args + ['--apply' => true, '--replace' => true])->assertSuccessful();
        $this->assertNotSame($oldPath, $this->forms->resolve($manual, 'disassembly'));
        $this->assertFileExists($oldPath);
        $this->artisan('manual:import-print-form', array_replace($args, ['--manual-number' => 'wrong']))->assertFailed();
        $this->artisan('manual:import-print-form', array_replace($args, ['--sheet' => 'missing']))->assertFailed();
    }
}
