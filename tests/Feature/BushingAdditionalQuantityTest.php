<?php

namespace Tests\Feature;

use App\Models\{Code, Component, Process, ProcessName, WoBushing, WoBushingLine, WoBushingProcess};
use App\Services\{BushingSpecProcessGroups, WoBushingRelationalSync};
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\{BuildsDomainData, TestCase};

class BushingAdditionalQuantityTest extends TestCase
{
    use BuildsDomainData, DatabaseTransactions;

    /** @dataProvider startedBatchRoutes */
    public function test_only_system_admin_can_append_to_a_batch_without_changing_its_history(?int $routeNumber): void
    {
        $systemAdmin = $this->createUserWithRole('Admin');
        $admin = $this->createUserWithRole('Admin', ['is_admin' => false]);
        $wo = $this->createWorkorder(['user_id' => $systemAdmin->id]);
        $manualId = $wo->unit->manual_id;
        $part = Component::create(['manual_id' => $manualId, 'ipl_num' => '2-175',
            'bush_ipl_num' => '2-175', 'part_number' => '8806-11', 'name' => 'Bushing', 'is_bush' => true, 'units_assy' => 2]);
        $ndt = Process::create(['process_names_id' => ProcessName::whereIdentityName('NDT-4')->firstOrFail()->id,
            'process' => 'Original NDT specification']);
        $passivation = Process::create(['process_names_id' => ProcessName::whereIdentityName('Passivation')->firstOrFail()->id,
            'process' => 'Passivation specification for the manual']);
        $unlinked = Process::create(['process_names_id' => $passivation->process_names_id, 'process' => 'Other manual specification']);
        $ndt->manuals()->attach($manualId);
        $bushing = WoBushing::create(['workorder_id' => $wo->id]);
        $sync = app(WoBushingRelationalSync::class);
        $sync->syncFromGroupBushings($bushing, ['2-175' => ['items' => [$part->id => [
            'selected' => 1, 'qty' => 2, 'need_processes' => 1, 'ndt' => [$ndt->id],
        ]]]]);
        $line = $bushing->lines()->firstOrFail();
        $source = $line->processes()->firstOrFail();
        $batch = $source->batch;
        $vendor = \App\Models\Vendor::create(['name' => 'Original vendor']);
        $batch->update(['repair_order' => 'R9776', 'date_start' => '2026-12-01', 'date_finish' => '2026-12-03',
            'date_promise' => '2026-12-04', 'vendor_id' => $vendor->id, 'route_number' => $routeNumber,
            'route_label' => $routeNumber ? 'B4.1' : null, 'legacy_number' => $routeNumber ? null : 4,
            'manual_partition' => (bool) $routeNumber]);
        $original = [$line->fresh()->getAttributes(), $source->fresh()->getAttributes(), $batch->fresh()->getAttributes()];
        $url = route('wo_bushings.batches.append-process', $bushing);
        $edit = route('wo_bushings.edit', ['wo_bushing' => $bushing->id, 'fragment' => 1]);
        $payload = ['draft_token' => $sync->editState($bushing)['token'], 'line_id' => $line->id,
            'source_process_id' => $source->id, 'process_id' => $passivation->id];
        $authenticate = function ($user): void {
            $this->actingAs($user)->withSession(['auth.version' => (int) $user->auth_version,
                'password_hash_web' => $user->getAuthPassword()])->withHeaders(['X-Requested-With' => 'XMLHttpRequest']);
        };

        $authenticate($admin);
        $this->postJson($url, $payload)->assertForbidden();
        $authenticate($systemAdmin);
        $this->get($edit)->assertOk()->assertSee('Add process to batch')->assertSee('R9776');
        $this->postJson($url, $payload)->assertUnprocessable();
        $context = ['manual_id' => $manualId, 'workorder_id' => $wo->id, 'context' => 'bushing'];
        $this->get(route('processes.create', $context + ['process_name_id' => $passivation->process_names_id, 'modal' => 1]))
            ->assertOk()->assertSee('value="'.$passivation->process_names_id.'" selected>', false);
        $created = $this->postJson(route('processes.store'), $context + [
            'process_names_id' => $passivation->process_names_id, 'process' => 'Approved Passivation test specification',
        ])->assertOk()->assertJsonPath('success', true)->json('process.id');
        $passivation = Process::findOrFail($created);
        $payload['process_id'] = $passivation->id;
        $this->assertSame(1, $line->processes()->count());
        $this->postJson($url, array_replace($payload, ['source_process_id' => $source->id + 1]))->assertUnprocessable();
        $this->postJson($url, array_replace($payload, ['process_id' => $unlinked->id]))->assertUnprocessable();
        $this->postJson($url, array_replace($payload, ['process_id' => $ndt->id]))->assertUnprocessable();
        $result = $this->postJson($url, $payload)->assertOk()->assertJsonPath('column', 'passivation');
        $this->postJson($url, $payload)->assertUnprocessable();
        $payload['draft_token'] = $result->json('draft_token');
        $this->postJson($url, $payload)->assertUnprocessable();

        $new = $line->processes()->where('process_id', $passivation->id)->sole();
        $this->assertSame(2, $new->qty);
        $this->assertSame(1, $bushing->lines()->count());
        $this->assertSame(2, (int) $bushing->lines()->sum('qty'));
        $this->assertSame($batch->id, (int) $new->batch->supplements_batch_id);
        $this->assertEquals($routeNumber, $new->batch->route_number);
        $this->assertSame($routeNumber ? 'B4.1' : 'B4', $new->batch->route_label);
        foreach (['repair_order', 'vendor_id', 'date_start', 'date_finish', 'date_promise'] as $field) {
            $this->assertNull($new->batch->{$field});
            $this->assertNull($new->{$field});
        }
        $this->assertSame($original, [$line->fresh()->getAttributes(), $source->fresh()->getAttributes(), $batch->fresh()->getAttributes()]);
        $groups = app(BushingSpecProcessGroups::class)->build($wo);
        $this->assertCount(1, $groups);
        $this->assertSame(2, $groups[0]['total_qty']);
        $this->assertContains('Passivation', $groups[0]['processes']);
        $this->assertSame('R9776', $groups[0]['repair_orders']['NDT']);
        $this->assertSame('', $groups[0]['repair_orders']['Passivation']);
    }

    public static function startedBatchRoutes(): array
    {
        return ['numbered route' => [4], 'legacy route' => [null]];
    }

    public function test_ndt_options_collapse_formatting_duplicates_but_keep_saved_id_and_distinct_specs(): void
    {
        $name = new ProcessName(['name' => 'NDT-1']);
        $processes = collect([[101, 'ASTM E 1444.'], [102, 'ASTM   E 1444'], [103, 'Different limits']])
            ->map(function ($data) use ($name) {
                $process = new Process(['process_names_id' => 1, 'process' => $data[1]]);
                $process->id = $data[0];
                return $process->setRelation('process_name', $name);
            });
        $html = view('admin.wo_bushings.partials.ndt-options', [
            'ndtProcesses' => $processes, 'selectedNdt' => 102, 'bushingProcessComments' => [],
        ])->render();
        $this->assertSame(2, substr_count($html, '<option '));
        $this->assertStringContainsString('value="102"', $html);
        $this->assertStringNotContainsString('value="101"', $html);
        $this->assertStringContainsString('data-ndt-aliases="101,102"', $html);
        $this->assertStringContainsString('Different limits', $html);
        $this->assertStringContainsString('selected', $html);
    }

    public function test_same_part_can_be_added_again_with_shared_capacity_and_immutable_ro_history(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $wo = $this->createWorkorder(['user_id' => $admin->id]);
        $part = Component::create(['manual_id' => $wo->unit->manual_id, 'ipl_num' => '8-100',
            'bush_ipl_num' => '8-100', 'part_number' => 'REPEAT-BUSH', 'name' => 'Bushing', 'is_bush' => true, 'units_assy' => 4]);
        $variant = Component::create(['manual_id' => $wo->unit->manual_id, 'ipl_num' => '8-100A',
            'bush_ipl_num' => '8-100', 'part_number' => 'REPEAT-OVERSIZE', 'name' => 'Bushing', 'is_bush' => true, 'units_assy' => 4]);
        $type = ProcessName::whereIdentityName('NDT-4')->firstOrFail();
        $process = Process::create(['process_names_id' => $type->id, 'process' => 'Inspection']);
        $process->manuals()->attach($wo->unit->manual_id);
        $bushing = WoBushing::create(['workorder_id' => $wo->id]);
        $code = Code::firstOrCreate(['name' => 'Worn'], ['code' => 'K']);
        $sync = app(WoBushingRelationalSync::class);
        $item = ['selected' => 1, 'qty' => 2, 'codes_id' => $code->id, 'need_processes' => 1, 'ndt' => [$process->id]];
        $groups = ['8-100' => ['items' => [$part->id => $item]]];
        $sync->syncFromGroupBushings($bushing, $groups);
        $original = $bushing->lines()->firstOrFail();
        $step = $original->processes()->firstOrFail();
        $step->batch->update(['repair_order' => 'RO-LOCKED']);
        $lineBefore = $original->fresh()->getAttributes();
        $stepBefore = $step->fresh()->getAttributes();
        $batchBefore = $step->batch->fresh()->getAttributes();
        $this->actingAs($admin)->withSession(['auth.version' => (int) $admin->auth_version,
            'password_hash_web' => $admin->getAuthPassword()])->withHeaders(['X-Requested-With' => 'XMLHttpRequest']);
        $edit = $this->get(route('wo_bushings.edit', $bushing))->assertOk();
        $this->assertEmpty($edit->viewData('bushData'));
        $edit->assertSee('History — locked')->assertSee('RO-LOCKED');
        $token = $edit->viewData('draftToken');
        $payload = ['draft_token' => $token, 'group_bushings' => $groups];
        $url = route('wo_bushings.update', $bushing);
        // Old edit pages cannot overwrite or reinterpret historical quantities.
        $this->putJson($url, ['group_bushings' => $groups])->assertUnprocessable();
        $excess = $payload;
        $excess['group_bushings']['8-100']['items'][$part->id]['qty'] = 3;
        $this->putJson($url, $excess)->assertUnprocessable()->assertJsonValidationErrors('group_bushings');
        $excess['group_bushings']['8-100']['items'][$part->id]['do_not_order'] = 1;
        $this->putJson($url, $excess)->assertUnprocessable();
        $excess['group_bushings']['8-100']['items'] = [$variant->id => array_merge($item, ['qty' => 3])];
        $this->putJson($url, $excess)->assertUnprocessable();
        $this->putJson($url, $payload)->assertOk()->assertJsonPath('success', true);
        $this->assertSame([2, 2], $bushing->lines()->orderBy('id')->pluck('qty')->all());
        $new = $bushing->lines()->where('id', '!=', $original->id)->firstOrFail();
        $this->assertSame($part->id, $new->component_id);
        $newBatch = $new->processes()->firstOrFail()->batch;
        $this->assertNotSame($step->batch_id, $newBatch->id);
        $this->assertNull($newBatch->repair_order);
        $this->assertSame([2, 2], array_column(app(BushingSpecProcessGroups::class)->build($wo), 'total_qty'));
        // A retried stale POST cannot add another copy or overwrite intervening changes.
        $this->putJson($url, $payload)->assertUnprocessable();
        $payload['draft_token'] = $sync->editState($bushing)['token'];
        $this->putJson($url, $payload)->assertOk();
        $this->assertSame(4, (int) $bushing->lines()->sum('qty'));
        $this->assertSame($lineBefore, $original->fresh()->getAttributes());
        $this->assertSame($stepBefore, $step->fresh()->getAttributes());
        $this->assertSame($batchBefore, $step->batch->fresh()->getAttributes());
        // Starting the draft after the edit page was opened invalidates that page.
        $payload['draft_token'] = $sync->editState($bushing)['token'];
        $newBatch->update(['repair_order' => 'RO-NEXT']);
        $this->putJson($url, $payload)->assertUnprocessable();
        $edit = $this->get(route('wo_bushings.edit', $bushing))->assertOk();
        $this->assertEmpty($edit->viewData('bushData'));
        $payload['draft_token'] = $edit->viewData('draftToken');
        $this->putJson($url, $payload)->assertUnprocessable();
    }
}
