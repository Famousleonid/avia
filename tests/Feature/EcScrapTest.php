<?php

namespace Tests\Feature;

use App\Models\{Code, EcRegisterEntry, Necessary, ProcessName, Tdr};
use App\Services\{EcScrap, EcStandaloneRegister, WorkorderPartsList};
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\{BuildsDomainData, TestCase};

class EcScrapTest extends TestCase
{
    use BuildsDomainData, DatabaseTransactions;

    private function fixture(bool $access = true): array
    {
        $tech = $this->createUserWithRole('Technician');
        $this->actingAs($access ? $this->createUserWithRole('Manager', ['ec_access' => true]) : $tech);
        $wo = $this->createWorkorder(['user_id' => $tech->id, 'scope_type' => 'full_unit']);
        $part = $this->createComponent($wo->unit->manuals, ['ipl_num' => '1-270', 'units_assy' => 2]);
        Necessary::firstOrCreate(['name' => 'Order New']);
        $tdr = Tdr::create([
            'workorder_id' => $wo->id, 'component_id' => $part->id, 'serial_number' => 'SN-001',
            'tdr_type' => Tdr::TYPE_COMPONENT_TDR, 'qty' => 1, 'use_tdr' => true, 'use_process_forms' => true,
            'necessaries_id' => Necessary::firstOrCreate(['name' => 'Repair'])->id,
            'codes_id' => Code::firstOrCreate(['name' => 'Damage'])->id,
        ]);

        return [$tdr, $this->card($tdr), $tech];
    }

    private function card(Tdr $part): EcRegisterEntry
    {
        $register = app(EcStandaloneRegister::class);
        $ec = $register->insertProcess($part, [
            'process_names_id' => ProcessName::firstOrCreate(['name' => 'EC'], ['process_sheet_name' => 'EC'])->id,
            'processes' => [],
        ]);
        $register->createDraft($ec, $part, auth()->user());

        return EcRegisterEntry::where('tdr_process_id', $ec->id)->sole();
    }

    private function confirmData(array $prompt, string $decision): array
    {
        return ['confirmed' => 1, 'decision' => $decision, 'token' => $prompt['token'],
            'scrap_reason' => $prompt['reason'], 'revision_id' => $prompt['revision_id'], 'scrapped_on' => today()->toDateString()];
    }

    public function test_scrap_reason_edits_preserve_the_ec_decision_and_previous_scrap_text(): void
    {
        [$part, $card] = $this->fixture();
        $this->get(route('ec.register.edit', ['entry' => $card, 'card_window' => 1]))->assertOk()
            ->assertSee('data-scrap-reasons', false)->assertSee('data-reason-edit', false)->assertSee('scrap-reasons.js');
        $this->patchJson(route('scrap-reasons.update'), ['revision' => 0, 'options' => ['Crack detected']])->assertOk();
        $card->update(['status' => 'rejected', 'approval_number' => 'Denied by customer']);
        $prompt = EcScrap::prompt($card->fresh());
        $text = $prompt['reason'].' — Crack detected, see NDT report 47';
        $this->postJson($prompt['url'], ['scrap_reason' => $text] + $this->confirmData($prompt, 'scrap_only'))->assertOk();
        $this->patchJson(route('scrap-reasons.update'), ['revision' => 1, 'options' => []])->assertOk();
        $this->assertSame($text, $part->fresh()->scrap_reason);
        $this->assertDatabaseHas('tdr_scraps', ['tdr_id' => $part->id, 'reason' => $text]);
        $this->assertSame('rejected', $card->fresh()->status);
        $this->assertSame('Denied by customer', $card->fresh()->approval_number);
    }

    public function test_customer_order_requires_confirmation_and_addresses_only_one_serial(): void
    {
        [$part, $card, $tech] = $this->fixture();
        $other = $part->replicate();
        $other->serial_number = 'SN-002';
        $other->save();
        $unrelated = $this->card($other);
        $older = $this->card($part);
        $older->update(['status' => 'approved', 'approval_number' => 'EC-101', 'ec_fee' => 125]);
        $before = $older->fresh()->getAttributes();
        $prompt = $this->patchJson(route('ec.register.update', $card), [
            'inline' => 1, 'version' => 1, 'approval_choice' => 'Denied by customer', 'approval_choices_revision' => 0,
        ])->assertOk()->assertJsonPath('scrapPrompt.source', 'customer')->json('scrapPrompt');
        $data = $this->confirmData($prompt, 'order_new');
        $this->postJson($prompt['url'], ['confirmed' => 0] + $data)->assertUnprocessable();
        $this->assertFalse($part->refresh()->isScrapped());
        $this->assertEmpty(app(WorkorderPartsList::class)->rows($part->workorder));
        $this->assertCount(0, $tech->notifications);
        $this->deleteJson(route('tdrs.destroy', $part))->assertUnprocessable();
        $this->patchJson(route('tdrs.scrap', $part), $data)->assertUnprocessable();
        $response = $this->postJson($prompt['url'], $data)->assertOk()->assertJsonPath('notified', true);
        $this->assertEqualsCanonicalizing([$card->id, $older->id], $response->json('entries'));
        $this->postJson($prompt['url'], $data)->assertConflict();
        $this->assertTrue($part->refresh()->isScrapped());
        $this->assertFalse($other->refresh()->isScrapped());
        $this->assertFalse((bool) EcRegisterEntry::withWorksheetDocuments()->find($unrelated->id)->part_scrapped);
        $this->assertTrue((bool) EcRegisterEntry::withWorksheetDocuments()->find($older->id)->part_scrapped);
        $this->assertSame($before, $older->fresh()->getAttributes());
        $this->assertSame('rejected', $card->refresh()->status);
        $this->assertSame(2, $part->tdrProcesses()->count());
        $replacement = $part->replacedByTdr;
        $this->assertTrue($replacement->isOrderNew());
        $this->assertSame($replacement->id, $response->json('replacement_id'));
        $row = app(WorkorderPartsList::class)->rows($part->workorder)->sole();
        $this->assertSame($replacement->id, $row->tdr_id);
        $this->assertEquals(1, $row->qty);
        $this->assertDatabaseHas('tdr_scraps', ['tdr_id' => $part->id, 'ec_register_entry_id' => $card->id,
            'process_id' => $card->tdr_process_id, 'decision_source' => 'customer', 'replacement_id' => $replacement->id]);
        $notice = $tech->notifications()->sole()->data;
        $this->assertSame('ec_part_scrapped', $notice['event']);
        $this->assertStringContainsString('SN-001', $notice['text']);
        $this->assertStringContainsString('Parts List', $notice['text']);
        $this->deleteJson(route('tdrs.destroy', $part))->assertUnprocessable();
        $this->deleteJson(route('tdrs.destroy', $replacement))->assertUnprocessable();
    }

    public function test_revision_scrap_only_keeps_fee_and_history_without_replacement(): void
    {
        \Illuminate\Support\Facades\Storage::fake('private');
        [$part, $card, $tech] = $this->fixture();
        $response = $this->postJson(route('ec.register.revisions.store', $card), [
            'creation_token' => (string) Str::uuid(), 'ec_fee' => '102.50',
            'received' => [\Illuminate\Http\UploadedFile::fake()->createWithContent('reply.pdf', "%PDF-1.4\n% EC\n")],
            'approval_choice' => 'Denied by OEM', 'approval_choices_revision' => 0,
        ])->assertOk()->assertHeader('X-EC-Scrap');
        $prompt = json_decode(rawurldecode($response->headers->get('X-EC-Scrap')), true);
        $revision = $card->revisions()->sole();
        $reply = $card->revisionDocuments()->sole();
        $this->assertSame($revision->id, $prompt['revision_id']);
        $data = $this->confirmData($prompt, 'scrap_only');
        $this->postJson($prompt['url'], ['revision_id' => null] + $data)->assertConflict();
        $this->postJson($prompt['url'], $data)->assertOk()->assertJsonPath('replacement_id', null);
        $this->assertTrue($part->refresh()->isScrapped());
        $this->assertNull($part->replaced_by_tdr_id);
        $this->assertEmpty(app(WorkorderPartsList::class)->rows($part->workorder));
        $this->assertNull($part->workorder->done_at);
        $this->assertSame('102.50', $revision->fresh()->ec_fee);
        $this->deleteJson(route('ec.register.revisions.destroy', [$card, $revision]),
            ['version' => $revision->version, 'pdf_count' => 1])->assertUnprocessable();
        $this->assertNotSoftDeleted($revision);
        $this->assertSame($reply->id, $card->revisionDocuments()->sole()->id);
        $this->assertFileExists($reply->getPath());
        $this->assertSame('draft', $card->fresh()->status);
        $this->assertDatabaseHas('tdr_scraps', ['tdr_id' => $part->id, 'ec_register_revision_id' => $revision->id,
            'decision_source' => 'oem', 'replacement_id' => null]);
        $this->assertStringContainsString('No replacement', $tech->notifications()->sole()->data['text']);
        $body = route('tdr-processes.processesBody', $part);
        $undo = route('tdrs.undo-scrap', $part);
        $payload = ['scrap_id' => DB::table('tdr_scraps')->where('tdr_id', $part->id)->value('id'),
            'undo_reason' => 'Wrong serial'];
        $manager = auth()->user();
        $this->flushSession();
        $this->actingAs($this->createUserWithRole('Manager', ['ec_access' => false])->fresh());
        $this->get($body)->assertOk()->assertDontSee('Undo Scrap');
        $this->patchJson($undo, $payload)->assertForbidden();
        $this->flushSession();
        $this->actingAs($manager->fresh());
        $this->get($body)->assertOk()->assertSee('Undo Scrap')->assertSee('EC decision remains');
        $this->patchJson($undo, $payload)->assertOk();
        $this->assertFalse($part->fresh()->isScrapped());
        $this->assertSame($revision->getRawOriginal(), $revision->fresh()->getRawOriginal());
        $this->assertSame($reply->id, $card->revisionDocuments()->sole()->id);
        $this->assertFileExists($reply->getPath());
        $this->assertTrue($card->events()->where('action', 'Scrap undone')->exists());
    }

    public function test_technician_cannot_confirm_or_bypass_a_decision_or_erase_a_prepared_card(): void
    {
        [$part, $card] = $this->fixture(false);
        $card->update(['notes' => 'Prepared']);
        $this->deleteJson(route('tdrs.destroy', $part))->assertUnprocessable();
        $this->get(route('tdr-processes.processesBody', $part))->assertOk()
            ->assertDontSee('data-scrap-process="'.$card->tdr_process_id.'"', false);
        $card->update(['status' => 'rejected']);
        $prompt = EcScrap::prompt($card);
        $data = $this->confirmData($prompt, 'order_new');
        $this->postJson($prompt['url'], $data)->assertForbidden();
        $this->patchJson(route('tdrs.scrap', $part), ['process_id' => $card->tdr_process_id] + $data)->assertUnprocessable();
        $this->patchJson(route('tdrs.scrap', $part), $data)->assertUnprocessable();
        $this->putJson(route('tdrs.update', $part), ['necessaries_id' => Necessary::where('name','Order New')->value('id')])
            ->assertUnprocessable();
        $this->assertFalse($part->refresh()->isScrapped());
        $this->assertSame('Prepared', $card->refresh()->notes);
    }

    public function test_stale_decision_and_conflicting_serial_cannot_scrap(): void
    {
        [$part, $card] = $this->fixture();
        $card->update(['status' => 'rejected']);
        $prompt = EcScrap::prompt($card);
        $card->update(['affected_serial_number' => 'OTHER']);
        $this->assertArrayHasKey('blocked', EcScrap::prompt($card));
        $this->postJson($prompt['url'], $this->confirmData($prompt, 'order_new'))->assertConflict();
        $this->assertFalse(DB::table('tdr_scraps')->where('tdr_id', $part->id)->exists());
    }

    public function test_embedded_card_can_resume_after_cancel_and_history_is_read_only_for_deletion(): void
    {
        [$part, $card, $tech] = $this->fixture();
        $url = route('ec.register.edit', ['entry' => $card, 'card_window' => 1]);
        $this->patch(route('ec.register.update', $card), [
            'card_window' => 1, 'version' => 1, 'description' => $card->description, 'type' => 'CONC',
            'status' => 'rejected', 'approval_choice' => 'Denied by customer', 'approval_choices_revision' => 0,
        ])->assertRedirect($url)->assertSessionHas('ec_scrap_prompt');
        $this->get($url)->assertOk()->assertSee('data-auto="1"', false)->assertSee('data-ec-scrap-open', false);
        $this->get($url)->assertOk()->assertSee('data-auto="0"', false)->assertSee('data-ec-scrap-open', false);
        $this->assertFalse($part->refresh()->isScrapped());
        $this->assertEmpty($tech->notifications);
        $prompt = EcScrap::prompt($card->refresh());
        $data = $this->confirmData($prompt, 'scrap_only');
        $this->postJson($prompt['url'], ['scrapped_on' => today()->addDay()->toDateString()] + $data)->assertUnprocessable();
        $this->postJson($prompt['url'], $data)->assertOk();
        $this->get($url)->assertOk()->assertSee('SCRAP')->assertDontSee('data-ec-scrap-open', false)
            ->assertDontSee('+ Add revision');
        $this->deleteJson(route('ec.register.destroy', $card), [
            'version' => $card->version, 'remove_process' => true,
        ])->assertUnprocessable();
        $this->assertNotSoftDeleted($card);
    }

    private function assembly(Tdr $part, string $ipl, bool $orderable = true)
    {
        $manual = $part->workorder->unit->manuals;
        $head = $this->createComponent($manual, ['ipl_num' => $ipl, 'part_number' => 'ASSY-'.$ipl, 'np' => !$orderable]);
        $group = \App\Models\ManualPartGroup::create([
            'manual_id' => $manual->id, 'type' => 'assy', 'behavior' => 'bundle', 'code' => 'ASSY-'.$ipl,
            'name' => $head->part_number, 'applies_to' => ['prl'],
        ]);
        $option = $group->options()->create(['component_id' => $head->id, 'part_number' => $head->part_number,
            'ipl_num' => $ipl, 'option_kind' => 'assy', 'is_default' => true]);
        foreach ([$head->id, $part->component_id] as $member) {
            $option->coverages()->create(['component_id' => $member, 'qty' => 1, 'applies_to' => ['prl']]);
        }

        return $option;
    }

    public function test_np_order_uses_only_eligible_assy_and_covers_bushing_quantity_in_parts_list(): void
    {
        [$part, $card, $tech] = $this->fixture();
        $part->component->forceFill(['np' => true])->save();
        $option = $this->assembly($part, '1-200');
        $this->assembly($part, '1-220', false);
        $this->assembly($part, '1-230')->group->update(['applies_to' => ['ndt']]);
        $bush = $this->createComponent($part->workorder->unit->manuals, ['ipl_num' => '1-280', 'is_bush' => true]);
        $option->coverages()->create(['component_id' => $bush->id, 'qty' => 2, 'applies_to' => ['prl']]);
        $bushOrder = Tdr::create([
            'workorder_id' => $part->workorder_id, 'tdr_type' => Tdr::TYPE_ORDER_NEW,
            'component_id' => $bush->id, 'order_component_id' => $bush->id, 'qty' => 3,
            'codes_id' => $part->codes_id, 'necessaries_id' => Necessary::where('name', 'Order New')->value('id'),
        ]);
        $card->update(['status' => 'rejected', 'approval_number' => 'Denied by customer']);
        $prompt = EcScrap::prompt($card->fresh());
        $this->assertTrue($prompt['allowOrder']);
        $this->assertSame([$option->component_id], array_column($prompt['assemblies'], 'id'));
        $data = $this->confirmData($prompt, 'order_new');
        $this->postJson($prompt['url'], $data + ['assembly_id' => $bush->id])->assertUnprocessable();
        $this->postJson($prompt['url'], $data)->assertOk();
        $replacement = $part->refresh()->replacedByTdr;
        $this->assertSame($part->component_id, $replacement->component_id);
        $this->assertSame($option->component_id, $replacement->order_component_id);
        $rows = app(WorkorderPartsList::class)->rows($part->workorder);
        $this->assertSame($option->part_number, $rows->where('tdr_id', $replacement->id)->sole()->component->part_number);
        $this->assertEquals(1, $rows->where('tdr_id', $bushOrder->id)->sum('qty'));
        $this->assertEquals(3, $bushOrder->fresh()->qty);
        $this->assertStringContainsString($option->part_number, $tech->notifications()->sole()->data['text']);
    }

    public function test_np_assembly_shares_supply_across_sizes_only_at_the_exact_original_ipl(): void
    {
        [$part, $card] = $this->fixture();
        $part->component->forceFill(['np' => true])->save();
        $assy = $this->assembly($part, '1-530A');
        $wo = $part->workorder;
        $manual = $wo->unit->manuals;
        $group = \App\Models\ManualPartGroup::create([
            'manual_id' => $manual->id, 'type' => 'oversize', 'behavior' => 'choose_one',
            'code' => 'BUSH-540A', 'name' => 'Bush 540A', 'applies_to' => ['prl'],
        ]);
        $bushing = \App\Models\WoBushing::create(['workorder_id' => $wo->id]);
        $sizes = [];
        foreach ([['1-540A', '1-540A', 1], ['1-543', '1-540A', 2], ['1-541', '1-540', 2]] as [$ipl, $original, $qty]) {
            $size = $this->createComponent($manual, ['ipl_num' => $ipl, 'bush_ipl_num' => $original,
                'is_bush' => true, 'units_assy' => 3, 'part_number' => 'BUSH-'.$ipl]);
            $sizes[] = $size;
            \App\Models\WoBushingLine::create(['wo_bushing_id' => $bushing->id, 'workorder_id' => $wo->id,
                'component_id' => $size->id, 'qty' => $qty, 'qty_remaining' => $qty, 'selection_active' => true]);
        }
        $option = $group->options()->create(['component_id' => $sizes[0]->id, 'part_number' => $sizes[0]->part_number,
            'ipl_num' => '1-540A', 'option_kind' => 'original', 'is_default' => true]);
        $assy->coverages()->create(['covered_manual_part_group_option_id' => $option->id, 'qty' => 2, 'applies_to' => ['prl']]);
        $card->update(['status' => 'rejected']);
        $prompt = EcScrap::prompt($card->fresh());
        $this->postJson($prompt['url'], $this->confirmData($prompt, 'order_new'))->assertOk();
        $rows = app(WorkorderPartsList::class)->rows($wo->fresh())->reject(fn ($row) => $row->crossed_out);
        $this->assertEquals(1, $rows->where('component.id', $assy->component_id)->sum('qty'));
        $this->assertEquals(0, $rows->where('component.id', $sizes[0]->id)->sum('qty'));
        $this->assertEquals(1, $rows->where('component.id', $sizes[1]->id)->sum('qty'));
        $this->assertEquals(2, $rows->where('component.id', $sizes[2]->id)->sum('qty'));
        $this->assertSame(1, $group->options()->count());
    }

    public function test_archived_assy_needs_confirmation_for_that_order_and_retains_receipt_identity(): void
    {
        [$part, $card] = $this->fixture();
        $part->component->forceFill(['np' => true])->save();
        $assy = $this->assembly($part, '1-530A');
        $oldPart = $this->createComponent($part->workorder->unit->manuals, ['ipl_num' => '1-535A']);
        $legacy = \App\Models\ComponentAssembly::create(['component_id' => $oldPart->id,
            'assy_part_number' => $assy->part_number, 'assy_ipl_num' => $assy->ipl_num, 'units_assy' => '1']);
        $order = Tdr::create([
            'workorder_id' => $part->workorder_id, 'tdr_type' => Tdr::TYPE_ORDER_NEW,
            'component_id' => $oldPart->id, 'order_component_id' => $oldPart->id,
            'order_component_assembly_id' => $legacy->id, 'qty' => 1, 'po_num' => 'PO-405', 'received' => '2026-01-02',
            'codes_id' => $part->codes_id, 'necessaries_id' => Necessary::where('name', 'Order New')->value('id'),
        ]);
        DB::table('components')->where('id', $oldPart->id)->update(['deleted_at' => now()]);
        $card->update(['status' => 'rejected']);
        $prompt = EcScrap::prompt($card->fresh());
        $this->assertTrue($prompt['assemblies'][0]['reuse']['archived']);
        $data = $this->confirmData($prompt, 'order_new') + ['expected_order_id' => $order->id];
        $this->postJson($prompt['url'], $data)->assertUnprocessable()->assertJsonValidationErrors('confirm_archived_order');
        $this->postJson($prompt['url'], $data + ['confirm_archived_order' => $order->id + 1])->assertUnprocessable();
        $this->assertFalse($part->fresh()->isScrapped());
        $this->assertSame($legacy->id, $order->fresh()->order_component_assembly_id);
        $this->postJson($prompt['url'], $data + ['confirm_archived_order' => $order->id])
            ->assertOk()->assertJsonPath('replacement_id', $order->id)->assertJsonPath('order_reused', true);
        $this->assertSame($oldPart->id, $order->refresh()->component_id);
        $this->assertSame($assy->component_id, $order->order_component_id);
        $this->assertNull($order->order_component_assembly_id);
        $this->assertSame(1, $part->workorder->tdrs()->orderNewRows()->count());
        $row = app(WorkorderPartsList::class)->rows($part->workorder)->sole();
        $this->assertSame('tdr:'.$order->id, $row->id);
        $this->assertEquals(1, $row->qty);
        $this->assertSame('PO-405', $row->po_num);
        $this->assertSame('2026-01-02', $order->received->toDateString());
    }

    public static function assyQuantities(): array
    {
        return ['one already ordered' => [1], 'two already ordered' => [2]];
    }

    /** @dataProvider assyQuantities */
    public function test_np_reuses_each_ordered_unit_once_for_two_serials(int $ordered): void
    {
        [$first, $card, $tech] = $this->fixture();
        $wo = $first->workorder;
        $first->component->forceFill(['np' => true])->save();
        $second = $first->replicate();
        $second->serial_number = 'SN-002';
        $second->save();
        $step = $second->tdrProcesses()->create(['processes' => [], 'sort_order' => 1,
            'date_start' => today(),
            'process_names_id' => ProcessName::whereIdentityName('Machining')->firstOrFail()->id]);
        $assy = $this->assembly($first, '1-530A');
        $old = Tdr::create([
            'workorder_id' => $wo->id, 'tdr_type' => Tdr::TYPE_ORDER_NEW,
            'component_id' => $assy->component_id, 'order_component_id' => $assy->component_id,
            'qty' => $ordered, 'po_num' => 'PO-123', 'received' => '2026-01-02',
            'codes_id' => $first->codes_id, 'necessaries_id' => Necessary::where('name', 'Order New')->value('id'),
        ]);
        $before = $old->fresh()->getAttributes();
        $card->update(['status' => 'rejected']);
        $prompt = EcScrap::prompt($card->fresh());
        $this->assertSame($old->id, $prompt['assemblies'][0]['reuse']['id']);
        $this->assertFalse($prompt['assemblies'][0]['reuse']['archived']);
        $this->postJson($prompt['url'], $this->confirmData($prompt, 'order_new') + ['expected_order_id' => $old->id])
            ->assertOk()->assertJsonPath('order_reused', true)->assertJsonPath('replacement_id', $old->id);
        $this->assertStringContainsString('No additional order needed', $tech->notifications()->sole()->data['text']);
        $this->assertSame($old->id, $first->fresh()->replaced_by_tdr_id);
        $this->assertSame(1, $wo->tdrs()->orderNewRows()->count());
        $this->assertSame($ordered, (int) app(WorkorderPartsList::class)->rows($wo)->sole()->qty);

        $url = route('tdrs.scrap', $second);
        $data = ['scrap_reason' => 'Beyond limits', 'decision' => 'order_new',
            'process_id' => $step->id, 'assembly_id' => $assy->component_id];
        $expected = $ordered === 1 ? 0 : $old->id;
        $this->patchJson($url, $data + ['expected_order_id' => $expected ? 0 : $old->id])->assertUnprocessable();
        $this->assertFalse($second->fresh()->isScrapped());
        $this->patchJson($url, $data + ['expected_order_id' => $expected])->assertOk();
        $this->patchJson($url, $data + ['expected_order_id' => $expected])->assertUnprocessable();
        $this->assertSame($ordered === 2, $second->fresh()->replaced_by_tdr_id === $old->id);
        $this->assertEqualsCanonicalizing($ordered === 1 ? ['SN-001'] : ['SN-001', 'SN-002'],
            $old->replacedParts()->pluck('serial_number')->all());
        $this->assertSame($before, $old->fresh()->getAttributes());
        $this->assertSame(2, $wo->tdrs()->originalStdParts()->count());
        $this->assertSame($ordered === 1 ? 2 : 1, $wo->tdrs()->orderNewRows()->count());
        $this->assertEquals(2, app(WorkorderPartsList::class)->rows($wo->fresh())->sum('qty'));
        $this->assertSame(2, DB::table('tdr_scraps')->whereIn('tdr_id', [$first->id, $second->id])->count());
        $otherLink = $second->fresh()->replaced_by_tdr_id;
        $this->patchJson(route('tdrs.undo-scrap', $first), [
            'scrap_id' => DB::table('tdr_scraps')->where('tdr_id', $first->id)->value('id'),
            'undo_reason' => 'Undo only SN-001',
        ])->assertOk()->assertJsonPath('order_action', 'keep');
        $this->assertFalse($first->fresh()->isScrapped());
        $this->assertTrue($second->fresh()->isScrapped());
        $this->assertSame($otherLink, $second->fresh()->replaced_by_tdr_id);
        $this->assertSame(1, \App\Services\TdrScrap::assemblies($first->fresh())[0]['reuse']['available']);
        $this->assertEquals(2, app(WorkorderPartsList::class)->rows($wo->fresh())->sum('qty'));
        $this->assertSame('rejected', $card->fresh()->status);
        $this->assertSame($before, $old->fresh()->getAttributes());
    }

    public function test_np_process_scrap_requires_choice_when_multiple_assemblies_are_available(): void
    {
        [$part] = $this->fixture(false);
        $part->component->forceFill(['np' => true])->save();
        $a = $this->assembly($part, '1-200');
        $b = $this->assembly($part, '1-200A');
        $step = $part->tdrProcesses()->create(['processes' => [], 'sort_order' => 2,
            'date_start' => today(),
            'process_names_id' => ProcessName::whereIdentityName('Machining')->firstOrFail()->id]);
        $this->get(route('tdr-processes.processesBody', $part))->assertOk()
            ->assertSee('Select assembly')->assertSee($a->part_number)->assertSee($b->part_number);
        $url = route('tdrs.scrap', $part);
        $data = ['scrap_reason' => 'Beyond limits', 'decision' => 'order_new', 'process_id' => $step->id];
        $this->patchJson($url, $data)->assertUnprocessable()->assertJsonValidationErrors('assembly_id');
        $this->patchJson($url, $data + ['assembly_id' => $part->component_id])->assertUnprocessable();
        $this->assertFalse($part->refresh()->isScrapped());
        $this->patchJson($url, $data + ['assembly_id' => $b->component_id])->assertOk();
        $this->assertSame($b->part_number, app(WorkorderPartsList::class)->rows($part->workorder)->sole()->component->part_number);
        $this->patchJson($url, $data + ['assembly_id' => $b->component_id])->assertUnprocessable();
        $this->assertSame(1, $part->workorder->tdrs()->orderNewRows()->count());
    }

    public function test_np_part_cannot_be_ordered_even_with_an_explicit_customer_denial(): void
    {
        [$part, $card, $tech] = $this->fixture();
        $part->component->forceFill(['np' => true])->save();
        $card->update(['status' => 'rejected', 'approval_number' => 'Denied by customer']);
        $prompt = EcScrap::prompt($card->fresh());
        $this->assertFalse($prompt['allowOrder']);
        $this->postJson($prompt['url'], $this->confirmData($prompt, 'order_new'))->assertUnprocessable();
        $this->assertFalse($part->refresh()->isScrapped());
        $this->assertEmpty($tech->notifications()->get());
        $this->postJson($prompt['url'], $this->confirmData($prompt, 'scrap_only'))->assertOk();
        $this->assertTrue($part->refresh()->isScrapped());
        $this->assertEmpty(app(WorkorderPartsList::class)->rows($part->workorder));
    }

    public function test_unlinked_legacy_and_closed_orders_cannot_be_scrapped_from_an_old_card(): void
    {
        [$part, $card] = $this->fixture();
        $card->update(['status' => 'rejected', 'approval_number' => 'Denied by OEM']);
        $prompt = EcScrap::prompt($card);
        $this->assertSame('oem', $prompt['source']);
        $data = $this->confirmData($prompt, 'order_new');
        $part->workorder->forceFill(['done_at' => now()])->save();
        $this->assertNull(EcScrap::prompt($card->fresh()));
        $this->postJson($prompt['url'], $data)->assertConflict();
        $part->workorder->forceFill(['done_at' => null])->save();
        $card->update(['tdr_process_id' => null]);
        $this->assertArrayHasKey('blocked', EcScrap::prompt($card->fresh()));
        $this->postJson($prompt['url'], $data)->assertNotFound();
        $this->assertFalse($part->refresh()->isScrapped());
    }
}
