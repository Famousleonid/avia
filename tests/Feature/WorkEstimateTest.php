<?php

namespace Tests\Feature;

use App\Models\Necessary;
use App\Models\ProcessName;
use App\Models\Tdr;
use App\Models\TdrProcess;
use App\Services\WorkEstimate;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\BuildsDomainData;
use Tests\TestCase;

class WorkEstimateTest extends TestCase
{
    use BuildsDomainData, DatabaseTransactions;

    public function test_initial_draft_seeds_only_current_scope_and_does_not_save(): void
    {
        $admin = $this->createUserWithRole('Admin', ['is_admin' => false]);
        $workorder = $this->createWorkorder(['modified' => 'PN-TO Amdt. 03']);
        $component = $this->createComponent($workorder->unit->manual, ['part_number' => 'PART-REPAIR']);
        $repair = Necessary::firstOrCreate(['name' => 'Repair']);
        $part = Tdr::create([
            'workorder_id' => $workorder->id, 'component_id' => $component->id, 'necessaries_id' => $repair->id,
            'qty' => 2, 'use_tdr' => true,
        ]);

        $process = ProcessName::create(['name' => 'Estimate Test Process', 'process_sheet_name' => 'NDT']);
        TdrProcess::create(['tdrs_id' => $part->id, 'process_names_id' => $process->id, 'processes' => []]);

        $estimate = route('tdrs.work-estimate.edit', $workorder);
        $main = route('mains.show', $workorder);
        $this->actingAs($admin)->get($main)->assertOk()
            ->assertSee('data-main-action="manual-drawings"', false)
            ->assertDontSee('data-main-action="estimate"', false)
            ->assertDontSee('data-main-action="disposition-report"', false)
            ->assertDontSee('data-main-action="logs"', false);
        $this->get(route('workorders.status.estimates', ['number' => $workorder->number]))
            ->assertOk()->assertSee('href="'.$estimate.'"', false);
        $this->get(route('tdrs.show', $workorder->id))->assertOk()->assertDontSee($estimate);
        $this->get($estimate)
            ->assertOk()->assertSee('PN-TO Amdt. 03')->assertSee('PART-REPAIR')
            ->assertSee('Preview document')->assertDontSee('Planned processes:')->assertDontSee('Estimate Test Process')
            ->assertSee('href="'.route('workorders.status.estimates', ['number' => $workorder->number]).'"', false);
        $this->assertNull($workorder->fresh()->work_estimate);
    }

    public function test_large_draft_keeps_pricing_in_the_editor_and_exports_without_it(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $workorder = $this->createWorkorder(['wo_estimate_amount' => '700']);
        $draft = app(WorkEstimate::class)->initialDraft($workorder);
        $draft['sections']['faults'] = 'Verified customer text';
        $draft['sections']['corrective_actions'] = "Planned processes: Legacy generated process.\nReviewed corrective action";
        $draft['sections']['tariff_surcharge'] = 'Reviewed tariff note';
        $draft['sections']['terms'] = 'Reviewed commercial note';
        $draft['header']['csn'] = '16801';
        $line = [
            'part_number' => 'CAD PLATE B', 'description' => 'Cadmium Plating', 'quantity' => 3,
            'condition' => 'NE', 'category' => 'Repair', 'unit_price' => '12.34',
        ];
        $draft['lines'] = array_fill(0, 456, $line);
        array_unshift($draft['lines'], array_replace($line, ['part_number' => 'CRATE', 'category' => 'Consumable', 'unit_price' => '0.00']));
        $draft['lines'][] = array_replace($line, ['part_number' => 'PASSIVATION', 'category' => ' repair ', 'unit_price' => null]);
        $draft['lines'][] = array_replace($line, ['part_number' => 'SEAL', 'category' => null, 'unit_price' => null]);

        $save = route('tdrs.work-estimate.update', $workorder);
        $print = route('tdrs.work-estimate.print', $workorder);
        $pdf = route('tdrs.work-estimate.pdf', $workorder);
        $preview = route('tdrs.work-estimate.preview', $workorder);

        $this->actingAs($admin)->get($pdf)->assertNotFound();
        $this->putJson($save, $draft)->assertOk()->assertJsonPath('revision', 1);
        $this->putJson($save, $draft)->assertStatus(409);
        $saved = $workorder->fresh();
        $this->assertCount(459, $saved->work_estimate['lines']);
        $this->assertSame('12.34', $saved->work_estimate['lines'][0]['unit_price']);
        $this->assertSame('CAD PLATE B', $saved->work_estimate['lines'][0]['part_number']);
        $this->assertSame('16801', $saved->work_estimate['header']['csn']);
        $this->assertSame('Reviewed tariff note', $saved->work_estimate['sections']['tariff_surcharge']);
        $this->assertEquals(700, $saved->wo_estimate_amount);

        // Simulate a draft saved before repair rows were grouped.
        unset($draft['header']['fax'], $draft['header']['tail_number']);
        $workorder->work_estimate = array_replace($draft, ['revision' => 1]);
        $workorder->save();
        $rowOrder = ['CAD PLATE B', 'PASSIVATION', 'CRATE', 'SEAL'];
        $this->get(route('tdrs.work-estimate.edit', $workorder))->assertOk()
            ->assertSeeInOrder($rowOrder)->assertSee('Reviewed corrective action')->assertDontSee('Planned processes:')
            ->assertSee('Unit Price')->assertSee('Amount')->assertSee('Priced lines subtotal')->assertSee('12.34');
        $this->get($print)->assertOk()->assertSee('Verified customer text')->assertSeeInOrder($rowOrder)
            ->assertSee('Reviewed corrective action')->assertDontSee('Planned processes:')
            ->assertSeeInOrder(['Ref #:', 'Phone #:', 'Fax #:', 'Email:', 'CSN: 16801', 'Engine Number:', 'Tail Number:', 'Serial Numbers:'])
            ->assertSeeInOrder(['Symptoms:', 'Symptom', 'Faults:', 'Fault Found', 'Corrective Actions:', 'Implementation of Tariff Surcharge',
                'Reviewed tariff note', 'Corrective Action', 'Reviewed corrective action', 'Reviewed commercial note'])
            ->assertDontSee('<h2>Terms</h2>', false)->assertDontSee('P/N or Service')->assertDontSee('Cond.')
            ->assertDontSee('Unit Price')->assertDontSee('Amount')->assertDontSee('12.34')
            ->assertDontSee('37.02')->assertDontSee('pending pricing');
        $download = $this->get($pdf)->assertOk()->assertHeader('content-type', 'application/pdf')
            ->assertDownload('Work-Estimate-WO-'.$workorder->number.'.pdf');
        $this->assertStringStartsWith('%PDF-', $download->getContent());
        $inline = $this->get($preview)->assertOk()->assertHeader('content-type', 'application/pdf')
            ->assertHeader('content-disposition', 'inline; filename=Work-Estimate-WO-'.$workorder->number.'.pdf');
        $this->assertStringStartsWith('%PDF-', $inline->getContent());
    }

    public function test_estimate_requires_the_admin_role_even_with_marketing_access(): void
    {
        $manager = $this->createUserWithRole('Manager');
        $this->grantFeatureAccess($manager, 'marketing');
        $workorder = $this->createWorkorder();

        $this->actingAs($manager)->get(route('mains.show', $workorder))->assertOk()
            ->assertDontSee('data-main-action="estimate"', false);
        $this->get(route('tdrs.work-estimate.edit', $workorder))->assertForbidden();
        $this->get(route('tdrs.work-estimate.print', $workorder))->assertForbidden();
        $this->get(route('tdrs.work-estimate.preview', $workorder))->assertForbidden();
        $this->get(route('tdrs.work-estimate.pdf', $workorder))->assertForbidden();
        $this->putJson(route('tdrs.work-estimate.update', $workorder), [])->assertForbidden();
    }
}
