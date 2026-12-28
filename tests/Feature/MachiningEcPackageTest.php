<?php

namespace Tests\Feature;

use App\Models\EcRegisterEntry;
use App\Models\Process;
use App\Models\ProcessName;
use App\Models\Tdr;
use App\Models\TdrProcess;
use App\Services\EcStandaloneRegister;
use App\Services\SpecialProcessEcRows;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\BuildsDomainData;
use Tests\TestCase;

class MachiningEcPackageTest extends TestCase
{
    use BuildsDomainData, DatabaseTransactions;

    private Tdr $part;
    private TdrProcess $machining;
    private ProcessName $ecName;
    private array $ids;

    protected function setUp(): void
    {
        parent::setUp();
        $admin = $this->createUserWithRole('Admin', ['ec_access' => true]);
        $this->actingAs($admin);
        $order = $this->createWorkorder(['user_id' => $admin->id]);
        $part = $this->createComponent($order->unit->manual);
        $this->part = Tdr::create(['workorder_id' => $order->id, 'component_id' => $part->id, 'serial_number' => 'EC-ABC']);
        $name = ProcessName::whereIdentityName('Machining')->firstOrFail();
        $this->ecName = ProcessName::firstOrCreate(['name' => 'EC'], ['process_sheet_name' => 'EC']);
        $this->ids = array_map(fn ($repair) => Process::create(['process_names_id' => $name->id, 'process' => $repair])->id,
            ['Blend-out', 'Bushing', 'Thread']);
        $this->machining = $this->part->tdrProcesses()->create(['process_names_id' => $name->id,
            'processes' => $this->ids, 'sort_order' => 1,
            'specification_descriptions' => array_combine($this->ids, ['Upper lug', 'Lower bore', 'Rod end'])]);
    }

    private function edit(array $ids, array $extra = [])
    {
        return $this->putJson(route('tdr-processes.update', $this->machining), $extra + [
            'tdrs_id' => $this->part->id, 'edit_ec_requests' => true, 'ec_request_specs' => $ids,
            'processes' => [['process_names_id' => $this->machining->process_names_id, 'process' => $this->ids]],
        ]);
    }

    private function cards()
    {
        return EcRegisterEntry::where('workorder_id', $this->part->workorder_id);
    }

    public function test_three_repairs_share_one_ec_process_one_worksheet_row_and_one_restorable_sec(): void
    {
        $this->edit(array_reverse($this->ids))->assertOk();
        $this->edit($this->ids)->assertOk();
        $ec = $this->part->tdrProcesses()->where('process_names_id', $this->ecName->id)->sole();
        $entry = $this->cards()->sole();
        $sec = $entry->form_line;
        $this->assertSame($ec->id, $entry->tdr_process_id);
        $this->assertSame($this->ids, $ec->ecRepairIds());
        $this->assertSame(2, $ec->sort_order);
        $this->get(route('ec.register.index'))->assertOk()->assertViewHas('worksheetRows', fn ($rows) => $rows->count() === 1);
        $this->get(route('ec.register.edit', $entry))->assertOk()
            ->assertSeeInOrder(['A. Blend-out · Upper lug', 'B. Bushing · Lower bore', 'C. Thread · Rod end']);
        $body = $this->get(route('tdr-processes.processesBody', $this->part))->assertOk()
            ->assertSeeInOrder(['Blend-out (EC)', 'Bushing (EC)', 'Thread (EC)', 'A. Blend-out', 'B. Bushing', 'C. Thread']);
        $this->assertSame(1, substr_count($body->getContent(), 'data-standalone-ec-row'));
        $column = (object) ['component' => (object) ['id' => $this->part->id], 'hasQuarantine' => false];
        $rows = app(SpecialProcessEcRows::class)->forPages(
            collect([collect([$column])]), collect([$this->part->fresh()->load('tdrProcesses.processName')]),
            collect([$this->machining->processName])
        )->sole();
        $this->assertCount(2, $rows);
        $this->assertSame([$this->part->id.':single' => $ec->id], $rows->last()->standaloneEcCells);
        $this->edit([])->assertOk();
        $this->assertSoftDeleted($entry);
        $this->assertDatabaseMissing('ec_repair_links', ['ec_process_id' => $ec->id]);
        $this->postJson(route('ec.check.apply'), ['actions' => [[
            'action' => 'restore', 'entry_id' => $entry->id, 'version' => $entry->refresh()->version,
        ]]])->assertRedirect();
        $this->assertSame($entry->id, $this->cards()->sole()->id);
        $this->assertSame($sec, $entry->refresh()->form_line);
        $this->assertSame($this->ids, $entry->tdrProcess->ecRepairIds());
    }

    public function test_add_and_remove_preserve_letters_and_sent_card_starts_a_separate_package(): void
    {
        [$a, $b, $c] = $this->ids;
        $this->edit([$a])->assertOk();
        $card = $this->cards()->sole();
        $this->edit([$a, $b])->assertOk();
        $this->edit($this->ids)->assertOk();
        $this->edit([$a, $c])->assertOk();
        $this->assertSame($card->id, $this->cards()->sole()->id);
        $this->assertSame(['A. Blend-out · Upper lug', 'C. Thread · Rod end'], $card->fresh()->tdrProcess->ecRepairLines());
        $card->update(['sent_on' => '2026-12-18', 'status' => 'sent']);
        $this->edit($this->ids)->assertOk();
        $this->assertSame(2, $this->cards()->count());
        $this->assertSame([$a, $c], $card->fresh()->tdrProcess->ecRepairIds());
        $this->assertSame([$b], $this->cards()->whereKeyNot($card->id)->sole()->tdrProcess->ecRepairIds());
        $this->edit([$a, $b])->assertUnprocessable();
        $this->assertSame([$a, $c], $card->fresh()->tdrProcess->ecRepairIds());
    }

    public function test_adjacent_standalone_draft_keeps_its_own_process_and_card_after_unchecking(): void
    {
        $spec = Process::create(['process_names_id' => $this->ecName->id, 'process' => 'Standalone EC']);
        $this->postJson(route('tdr-processes.store'), ['tdrs_id' => $this->part->id,
            'processes' => [['process_names_id' => $this->ecName->id, 'processes' => [$spec->id]]]])->assertOk();
        $entry = $this->cards()->sole();
        $this->edit($this->ids)->assertOk();
        $this->assertSame($entry->id, $this->cards()->sole()->id);
        $this->assertSame($this->ids, $entry->fresh()->tdrProcess->ecRepairIds());
        $this->edit([])->assertOk();
        $this->assertSame($entry->id, $this->cards()->sole()->id);
        $this->assertNull($entry->fresh()->tdrProcess->ec_source_machining_id);
        $this->assertSame([$spec->id], TdrProcess::normalizeStoredProcessIds($entry->fresh()->tdrProcess->processes));
    }

    public function test_prepared_package_requires_manager_confirmation_and_keeps_fee(): void
    {
        $this->edit([$this->ids[0]])->assertOk();
        $card = $this->cards()->sole();
        $card->update(['ec_fee' => '100.50']);
        $confirm = ['ec_append_confirmation' => $card->id.':'.$card->version];
        $this->edit($this->ids)->assertUnprocessable();
        $this->get(route('tdr-processes.editForm', $this->machining))->assertOk()->assertSee('name="ec_append_confirmation"', false);
        $admin = auth()->user();
        $this->flushSession()->actingAs($this->createUserWithRole('Technician'));
        $this->edit($this->ids, $confirm)->assertUnprocessable();
        $this->flushSession()->actingAs($admin);
        $this->edit($this->ids, $confirm)->assertOk();
        $this->assertSame(10050, $this->cards()->sole()->totalEcFeeCents());
        $this->edit([])->assertUnprocessable();
    }

    public function test_pre_migration_single_requests_are_not_regrouped(): void
    {
        $register = app(EcStandaloneRegister::class);
        $before = [];
        foreach (array_slice($this->ids, 0, 2) as $id) {
            $ec = $register->insertProcess($this->part, ['process_names_id' => $this->ecName->id,
                'processes' => [$id], 'ec_source_machining_id' => $this->machining->id,
                'ec_source_specification_id' => $id, 'description' => 'Old repair '.$id], $this->machining);
            $register->createDraft($ec, $this->part, auth()->user());
            $before[$ec->id] = [$ec->fresh()->getAttributes(), $ec->ecRegisterEntry()->sole()->getAttributes()];
        }
        $this->edit($this->ids)->assertOk();
        $this->assertSame(3, $this->cards()->count());
        foreach ($before as $id => $values) {
            $previous = TdrProcess::findOrFail($id);
            $this->assertSame($values, [$previous->getAttributes(), $previous->ecRegisterEntry()->sole()->getAttributes()]);
            $this->assertCount(0, $previous->ecRepairLinks);
        }
    }
}
