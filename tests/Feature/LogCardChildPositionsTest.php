<?php

namespace Tests\Feature;

use App\Models\LogCard;
use App\Models\Code;
use App\Models\Component;
use App\Models\ManualPartGroup;
use App\Models\Necessary;
use App\Models\Tdr;
use App\Services\LogCardChildPositions;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\BuildsDomainData;
use Tests\TestCase;

class LogCardChildPositionsTest extends TestCase
{
    use BuildsDomainData, DatabaseTransactions;

    public function test_two_positions_keep_their_own_serials_through_create_edit_and_qa(): void
    {
        [$wo, $header, $left, $right, $leftPart, $rightPart] = $this->positionFixture();
        $draft = $this->get(route('log_card.partial', $wo))->assertOk();
        $draft->assertSee('data-lc-parent-position="LH"', false)
            ->assertSee('data-lc-parent-position="RH"', false)
            ->assertSee('data-lc-child-position="LH"', false)
            ->assertSee('data-lc-child-position="RH"', false)
            ->assertDontSee('lc-position-missing')
            ->assertDontSee('DUPLICATED-ACTUATOR');

        $rows = [$header, $left, $leftPart, $right, $rightPart];
        $this->postJson(route('log_card.store'), $this->payload($wo, $rows))->assertOk();
        $card = LogCard::where('workorder_id', $wo->id)->firstOrFail();
        $this->assertArrayNotHasKey((int) $leftPart['component_id'], $card->serialsByComponent());
        $this->get(route('log_card.partial', [$wo, 'edit' => 1]))->assertOk()
            ->assertSee('PIN-LH')->assertSee('PIN-RH');
        $this->get(route('log_card.logCardForm', $wo))->assertOk()->assertSeeInOrder(['LH', 'PIN-LH', 'RH', 'PIN-RH']);
        $this->get(route('quality.forms.log_card', $wo))->assertOk()
            ->assertSee('As Received')->assertSee('As dispatched')
            ->assertSeeInOrder(['ACT-LH', 'PIN-LH', 'ACT-RH', 'PIN-RH'])
            ->assertSee('data-row-reference="'.LogCardChildPositions::reference($leftPart).'"', false)
            ->assertSee('data-row-reference="'.LogCardChildPositions::reference($rightPart).'"', false)
            ->assertDontSee('data-qa-position-label', false);
        $this->get(route('quality.forms.certificate', $wo))->assertOk()
            ->assertSee('log:'.LogCardChildPositions::reference($leftPart))
            ->assertSee('log:'.LogCardChildPositions::reference($rightPart));

        $fields = ['side' => 'right', 'section' => 'primary', 'row' => 4, 'field' => 'serial_number', 'value' => 'QA-RH'];
        $this->postJson(route('quality.forms.log_card.update', $wo), $fields + [
            'row_reference' => LogCardChildPositions::reference($leftPart),
        ])->assertConflict();
        $this->postJson(route('quality.forms.log_card.update', $wo), $fields + [
            'row_reference' => LogCardChildPositions::reference($rightPart),
        ])->assertOk();
        $card->refresh();
        $this->assertSame('QA-RH', $card->component_data_out[4]['qa_serial_number']);
        $this->assertArrayNotHasKey('qa_serial_number', $card->component_data_out[2]);

        $this->putJson(route('log_card.update', $card), $this->payload($wo, $rows))->assertConflict();
        $rows[2]['serial_number'] = 'PIN-LH-CORRECTED';
        $this->putJson(route('log_card.update', $card), $this->payload($wo, $rows) + [
            'position_revision' => LogCardChildPositions::revision($card->component_data),
        ])->assertOk();
        $card->refresh();
        $this->assertSame('QA-RH', $card->component_data_out[4]['qa_serial_number']);
        $this->getJson(route('mobile.log-card.data', $wo))->assertOk()->assertJsonPath('data.read_only', true);
        $this->patchJson(route('mobile.log-card.rows.update', [$card, 2]), ['field' => 'serial_number', 'value' => 'OVERWRITE'])->assertStatus(423);
    }

    public function test_an_unselected_actuator_is_omitted_from_the_log_card(): void
    {
        [$wo, $header, $left, , $leftPart, $rightPart] = $this->positionFixture();
        $this->postJson(route('log_card.store'), $this->payload($wo, [$header, $left, $leftPart, $rightPart]))->assertUnprocessable();
        $this->postJson(route('log_card.store'), $this->payload($wo, [$header, $left, $leftPart]))->assertOk();

        $stored = LogCard::where('workorder_id', $wo->id)->firstOrFail()->component_data;
        $this->assertSame(['LH', 'LH'], array_column(json_decode($stored, true), 'log_card_position'));
        $this->get(route('log_card.logCardForm', $wo))->assertOk()->assertSee('PIN-LH')->assertDontSee('RH · Missing');
    }

    public function test_tdr_missing_requires_and_marks_the_actuator_and_all_its_part_positions(): void
    {
        [$wo, $header, $left, $right, $leftPart, $rightPart] = $this->positionFixture();
        $manual = Component::findOrFail($rightPart['component_id'])->manual;
        $rod = $this->createComponent($manual, ['ipl_num' => '1-30', 'part_number' => 'ROD-PN', 'log_card' => true, 'units_assy' => '1']);
        $this->createComponent($manual, ['ipl_num' => '1-20A', 'part_number' => 'PIN-ALT', 'log_card' => true, 'units_assy' => '1']);
        $missing = Code::firstOrCreate(['name' => Code::NAME_MISSING], ['code' => 'M']);
        $orderNew = Necessary::firstOrCreate(['name' => 'Order New']);
        $replacement = Component::where('manual_id', $right['manual_id'])->where('ipl_num', '2-355A')->value('id');
        Tdr::create(['workorder_id' => $wo->id, 'component_id' => $right['component_id'], 'order_component_id' => $replacement,
            'codes_id' => $missing->id, 'necessaries_id' => $orderNew->id, 'use_tdr' => true]);

        $this->get(route('log_card.partial', $wo))->assertOk()->assertSee('data-lc-tdr-missing="1"', false)
            ->assertSee('Reason for Removal')->assertSee('PIN-ALT')->assertDontSee('lc-position-missing');
        $rows = [$header, $left, $leftPart, $right, $rightPart];
        $this->postJson(route('log_card.store'), $this->payload($wo, [$header, $left, $leftPart]))->assertUnprocessable();
        $this->postJson(route('log_card.store'), $this->payload($wo, $rows))->assertUnprocessable();
        $rows[] = ['component_id' => $rod->id, 'manual_id' => $manual->id, 'log_card_position' => 'RH', 'included' => '1'];
        $this->postJson(route('log_card.store'), $this->payload($wo, $rows))->assertOk();

        $card = LogCard::where('workorder_id', $wo->id)->firstOrFail();
        $saved = collect(json_decode($card->component_data, true));
        $rightRows = $saved->where('log_card_position', 'RH')->values();
        $this->assertSame([$right['component_id'], $rightPart['component_id'], $rod->id], $rightRows->pluck('component_id')->map(fn ($id) => (int) $id)->all());
        $this->assertSame([(string) $missing->id, (string) $missing->id, (string) $missing->id], $rightRows->pluck('reason')->all());
        $this->assertSame(['', '', ''], $rightRows->pluck('serial_number')->all());
        $this->assertSame('PIN-LH', $saved->where('log_card_position', 'LH')->last()['serial_number']);
        $this->assertFalse($saved->where('log_card_position', 'LH')->contains(fn ($row) => LogCardChildPositions::missingFromTdr($row)));
        $this->assertSame(1, Tdr::where('workorder_id', $wo->id)->count());
        $this->get(route('log_card.logCardForm', $wo))->assertOk()->assertSeeInOrder(['52350-6', 'Missing', 'PIN-PN', 'Missing', 'ROD-PN', 'Missing']);
        $this->get(route('quality.forms.log_card', $wo))->assertOk()->assertSee('Missing');
        $this->get(route('quality.forms.certificate', $wo))->assertOk()->assertDontSee('log:'.LogCardChildPositions::reference($rightPart));
    }

    public function test_previously_recorded_missing_position_and_legacy_cards_are_preserved(): void
    {
        [$wo, $header, $left, $right] = $this->positionFixture();
        $missing = ['row_type' => 'manual', 'manual_id' => $header['manual_id'], 'log_card_position' => 'RH', 'log_card_missing' => '1'];
        $rows = [$header, $left, $missing];
        $this->postJson(route('log_card.store'), $this->payload($wo, $rows))->assertUnprocessable();
        $card = LogCard::create(['workorder_id' => $wo->id, 'component_data' => json_encode($rows)]);
        // The editor reads the stored JSON. MySQL can reorder its object keys on insert.
        $card->refresh();
        $this->putJson(route('log_card.update', $card), $this->payload($wo, $rows) + [
            'position_revision' => LogCardChildPositions::revision($card->component_data),
        ])->assertOk();
        $this->get(route('log_card.logCardForm', $wo))->assertOk()->assertSee('RH · Missing');
        $this->get(route('quality.forms.log_card', $wo))->assertOk()->assertSee('RH · Missing');
        $this->get(route('quality.forms.certificate', $wo))->assertOk()->assertDontSee('log:'.LogCardChildPositions::reference($missing));
        $outgoing = ['side' => 'right', 'section' => 'primary', 'row' => 2, 'row_reference' => LogCardChildPositions::reference($missing)];
        $this->postJson(route('quality.forms.log_card.update', $wo), $outgoing + ['field' => 'part_number', 'value' => '52350-8'])->assertOk();
        $this->postJson(route('quality.forms.log_card.update', $wo), $outgoing + ['field' => 'serial_number', 'value' => 'REPLACEMENT-RH'])->assertOk();
        $this->get(route('quality.forms.certificate', $wo))->assertOk()
            ->assertSee('log:'.LogCardChildPositions::reference($missing))->assertSee('REPLACEMENT-RH');
        $this->get(route('log_card.logCardForm', $wo))->assertOk()->assertSee('RH · Missing')->assertDontSee('REPLACEMENT-RH');

        $oldWo = $this->createWorkorder(['unit_id' => $wo->unit_id]);
        unset($right['log_card_position']);
        $oldCard = LogCard::create(['workorder_id' => $oldWo->id, 'component_data' => json_encode([$right])]);
        $original = $oldCard->refresh()->component_data;
        $this->get(route('log_card.partial', $oldWo))->assertOk()
            ->assertSee('data-lc-position-preview="RH"', false)
            ->assertSeeInOrder(['52350-6', 'Internal parts template', 'PIN-PN'])
            ->assertDontSee('data-lc-position-preview="LH"', false);
        $this->get(route('log_card.partial', [$oldWo, 'edit' => 1]))->assertOk()
            ->assertDontSee('data-lc-parent-position=', false)->assertDontSee('Internal parts template');
        $this->get(route('log_card.logCardForm', $oldWo))->assertOk()->assertDontSee('PIN-PN');
        $oldQa = $this->get(route('quality.forms.log_card', $oldWo))->assertOk()
            ->assertSee('As Received')->assertSee('As dispatched')->assertSee('ACT-RH');
        $this->assertDoesNotMatchRegularExpression('/data-row-reference="[a-f0-9]{64}"/', $oldQa->getContent());
        $this->assertSame($original, $oldCard->fresh()->component_data);
    }

    public function test_link_shows_only_the_actuator_when_no_internal_part_is_marked_for_log_card(): void
    {
        [$wo, $header, $left, , $leftPart] = $this->positionFixture();
        Component::whereKey($leftPart['component_id'])->update(['log_card' => false]);

        $this->get(route('log_card.partial', $wo))->assertOk()
            ->assertSee('data-lc-parent-position="LH"', false)->assertDontSee('data-lc-child-position=', false);
        $this->postJson(route('log_card.store'), $this->payload($wo, [$header, $left, $leftPart]))->assertUnprocessable();
        $this->postJson(route('log_card.store'), $this->payload($wo, [$header, $left]))->assertOk();
    }

    public function test_additional_manual_catalog_links_each_repeated_parent_without_manual_configuration(): void
    {
        $child = $this->createManual();
        $secondManual = $this->createManual();
        $primary = $this->createManual(['additional_manual_ids' => [$child->id, $secondManual->id]]);
        $admin = $this->createUserWithRole('Admin');
        $unit = $this->createUnit(['manual_id' => $primary->id]);
        $wo = $this->createWorkorder(['unit_id' => $unit->id, 'user_id' => $admin->id]);
        $this->actingAs($admin);
        $this->createUnit(['manual_id' => $child->id, 'part_number' => 'PILOT-ACTUATOR']);
        $this->createUnit(['manual_id' => $child->id, 'part_number' => 'PILOT-ACTUATOR-ALT']);
        $this->createUnit(['manual_id' => $secondManual->id, 'part_number' => 'PILOT-MANIFOLD']);
        $actuator = $this->createComponent($primary, [
            'ipl_num' => '2-350', 'part_number' => 'PILOT-ACTUATOR', 'units_assy' => '2', 'log_card' => true,
        ]);
        $this->createComponent($primary, [
            'ipl_num' => '2-350A', 'part_number' => 'PILOT-ACTUATOR-ALT', 'units_assy' => '2', 'log_card' => true,
        ]);
        $this->createComponent($child, [
            'ipl_num' => '1-1', 'part_number' => 'PILOT-ACTUATOR', 'name' => 'Child duplicate head', 'log_card' => true,
        ]);
        $this->createComponent($child, [
            'ipl_num' => '1-1A', 'part_number' => 'PILOT-UNREGISTERED-HEAD', 'log_card' => true,
        ]);
        $pin = $this->createComponent($child, ['ipl_num' => '1-20', 'part_number' => 'PILOT-PIN', 'log_card' => true]);
        $manifold = $this->createComponent($primary, [
            'ipl_num' => '2-285', 'part_number' => 'PILOT-MANIFOLD', 'log_card' => true,
        ]);
        $valve = $this->createComponent($secondManual, ['ipl_num' => '1-20', 'part_number' => 'PILOT-VALVE', 'log_card' => true]);

        $this->get(route('log_card.partial', $wo))->assertOk()
            ->assertSeeInOrder(['data-lc-parent-position="IPL 2-350 / Unit 1"', 'data-lc-child-position="IPL 2-350 / Unit 1"',
                'data-lc-parent-position="IPL 2-350 / Unit 2"', 'data-lc-child-position="IPL 2-350 / Unit 2"'], false)
            ->assertSee('data-lc-child-position="IPL 2-350A / Unit 1"', false)
            ->assertSee('data-lc-child-position="IPL 2-285"', false)
            ->assertDontSee('Child duplicate head')->assertDontSee('PILOT-UNREGISTERED-HEAD');

        $header = ['row_type' => 'manual', 'manual_id' => $primary->id, 'log_card_layout' => LogCardChildPositions::LAYOUT];
        $row = fn ($part, $position, $serial, $index = 0) => ['component_id' => $part->id, 'manual_id' => $part->manual_id,
            'log_card_position' => $position, 'serial_number' => $serial, 'unit_index' => $index, 'included' => '1'];
        $left = $row($actuator, 'IPL 2-350 / Unit 1', 'ACT-LH', 1);
        $right = $row($actuator, 'IPL 2-350 / Unit 2', 'ACT-RH', 2);
        $leftPart = $row($pin, 'IPL 2-350 / Unit 1', 'PIN-LH');
        $rightPart = $row($pin, 'IPL 2-350 / Unit 2', 'PIN-RH');
        $manifoldRow = $row($manifold, 'IPL 2-285', 'MANIFOLD-SN');
        $valveRow = $row($valve, 'IPL 2-285', 'VALVE-SN');
        $wrongChild = $row($valve, 'IPL 2-350 / Unit 2', 'VALVE-SN');
        $this->postJson(route('log_card.store'), $this->payload($wo, [$header, $left, $right, $wrongChild]))
            ->assertUnprocessable();

        $this->postJson(route('log_card.store'), $this->payload($wo, [$header, $left, $right, $rightPart, $leftPart, $manifoldRow, $valveRow]))
            ->assertOk();
        $card = LogCard::where('workorder_id', $wo->id)->firstOrFail();
        $order = ['ACT-LH', 'PIN-LH', 'ACT-RH', 'PIN-RH', 'MANIFOLD-SN', 'VALVE-SN'];
        $saved = collect(json_decode($card->component_data, true))->whereNotNull('component_id');
        $this->assertSame($order, $saved->pluck('serial_number')->all());
        $this->assertSame([1, 2], $saved->where('component_id', $actuator->id)->pluck('unit_index')->all());
        $this->get(route('log_card.partial', [$wo, 'edit' => 1]))->assertOk()->assertSee('PIN-LH')->assertSee('PIN-RH');
        $this->get(route('log_card.logCardForm', $wo))->assertOk()->assertSeeInOrder($order);
        $this->get(route('quality.forms.log_card', $wo))->assertOk()
            ->assertSee('As Received')->assertSee('As dispatched')->assertSeeInOrder($order);
    }

    public function test_only_the_matching_radio_variant_opens_the_child_manual(): void
    {
        $child = $this->createManual();
        $primary = $this->createManual(['additional_manual_ids' => [$child->id]]);
        $admin = $this->createUserWithRole('Admin');
        $wo = $this->createWorkorder(['unit_id' => $this->createUnit(['manual_id' => $primary->id])->id, 'user_id' => $admin->id]);
        $this->actingAs($admin);
        $ordinary = $this->createComponent($primary, ['ipl_num' => '2-210B', 'part_number' => 'ORDINARY', 'log_card' => true]);
        $linked = $this->createComponent($primary, ['ipl_num' => '2-210C', 'part_number' => 'LINKED-ASSY', 'log_card' => true]);
        $this->createUnit(['manual_id' => $child->id, 'part_number' => $linked->part_number]);
        $detail = $this->createComponent($child, ['ipl_num' => '1-20', 'part_number' => 'LINKED-DETAIL', 'log_card' => true]);
        $group = ManualPartGroup::create(['manual_id' => $primary->id, 'code' => 'VARIANT-ASSY',
            'name' => 'Variant assembly', 'type' => ManualPartGroup::TYPE_ASSY, 'behavior' => ManualPartGroup::BEHAVIOR_BUNDLE]);
        $group->options()->create(['component_id' => $ordinary->id, 'part_number' => $ordinary->part_number,
            'ipl_num' => $ordinary->ipl_num, 'option_kind' => 'assy'])
            ->coverages()->create(['component_id' => $linked->id, 'qty' => 1, 'expand_ipl_family' => false]);

        $this->get(route('log_card.partial', $wo))->assertOk()
            ->assertSee('data-lc-parent-choices', false)
            ->assertSee('data-lc-choice-position="IPL 2-210C"', false)
            ->assertSee('data-lc-child-position="IPL 2-210C"', false)
            ->assertDontSee('data-lc-child-position="IPL 2-210B"', false);

        $header = ['row_type' => 'manual', 'manual_id' => $primary->id, 'log_card_layout' => LogCardChildPositions::LAYOUT];
        $root = ['component_id' => $ordinary->id, 'manual_id' => $primary->id, 'included' => '1'];
        $nested = ['component_id' => $detail->id, 'manual_id' => $child->id, 'log_card_position' => 'IPL 2-210C', 'included' => '1'];
        $this->postJson(route('log_card.store'), $this->payload($wo, [$header, $root, $nested]))->assertUnprocessable();
        $this->postJson(route('log_card.store'), $this->payload($wo, [$header,
            array_replace($root, ['component_id' => $linked->id, 'log_card_position' => 'IPL 2-210C']), $nested]))
            ->assertOk();
    }

    public function test_catalog_leaves_empty_and_ambiguous_child_manuals_in_the_existing_picker(): void
    {
        $first = $this->createManual();
        $second = $this->createManual();
        $primary = $this->createManual(['additional_manual_ids' => [$first->id, $second->id]]);
        $admin = $this->createUserWithRole('Admin');
        $unit = $this->createUnit(['manual_id' => $primary->id, 'eff_code' => 'L']);
        $wo = $this->createWorkorder(['unit_id' => $unit->id, 'user_id' => $admin->id]);
        $this->actingAs($admin);
        foreach (['UNLOCK-LH' => 'L', 'UNLOCK-RH' => 'R'] as $partNumber => $side) {
            $this->createUnit(['manual_id' => $first->id, 'part_number' => $partNumber, 'eff_code' => $side]);
            $this->createComponent($primary, [
                'ipl_num' => $side === 'L' ? '1-40' : '1-41',
                'part_number' => $partNumber, 'eff_code' => $side, 'log_card' => true,
            ]);
        }
        $this->get(route('log_card.partial', $wo))->assertOk()
            ->assertSee('UNLOCK-LH')->assertSee('UNLOCK-RH')->assertDontSee('data-lc-child-position=', false);

        $this->createComponent($first, ['ipl_num' => '1-1', 'part_number' => 'UNLOCK-LH',
            'name' => 'Repeated assembly heading', 'log_card' => true]);
        $this->get(route('log_card.partial', $wo))->assertOk()
            ->assertDontSee('Repeated assembly heading')->assertDontSee('data-lc-child-position=', false);

        $this->createUnit(['manual_id' => $second->id, 'part_number' => 'UNLOCK-LH']);
        $this->createComponent($first, ['ipl_num' => '1-20', 'part_number' => 'FIRST-INTERNAL', 'log_card' => true]);
        $this->createComponent($second, ['ipl_num' => '1-20', 'part_number' => 'SECOND-INTERNAL', 'log_card' => true]);
        $this->get(route('log_card.partial', $wo))->assertOk()
            ->assertSee('FIRST-INTERNAL')->assertSee('SECOND-INTERNAL')->assertDontSee('data-lc-child-position=', false);
    }

    public function test_actuator_log_card_uses_only_the_current_workorder_catalog(): void
    {
        [$wo, $header, $left, , $leftPart] = $this->positionFixture();
        $this->get(route('log_card.partial', $wo))->assertOk()->assertSee('PIN-PN')
            ->assertDontSee('Source WO')->assertDontSee('Load Log Card parts');
        $this->postJson('/log_card/'.$wo->id.'/child-position-source')->assertNotFound();
        $left['source_log_card_id'] = 999;
        $this->postJson(route('log_card.store'), $this->payload($wo, [$header, $left, $leftPart]))->assertOk();
        $card = LogCard::where('workorder_id', $wo->id)->firstOrFail();
        $rows = json_decode($card->component_data, true);
        $this->assertArrayNotHasKey('source_log_card_id', $rows[1]);
        $this->assertSame('PIN-LH', $rows[2]['serial_number']);
    }

    private function positionFixture(): array
    {
        $admin = $this->createUserWithRole('Admin');
        $child = $this->createManual(['number' => '32-51-03']);
        $primary = $this->createManual(['number' => '32-21-06', 'additional_manual_ids' => [$child->id]]);
        $unit = $this->createUnit(['manual_id' => $primary->id, 'part_number' => '52000-31']);
        $wo = $this->createWorkorder(['unit_id' => $unit->id, 'user_id' => $admin->id]);
        $this->actingAs($admin);

        $left = $this->createComponent($primary, ['ipl_num' => '2-350', 'part_number' => '52350-5', 'log_card' => true, 'units_assy' => '1']);
        $this->createComponent($primary, ['ipl_num' => '2-350A', 'part_number' => '52350-7', 'log_card' => true, 'units_assy' => '1']);
        $right = $this->createComponent($primary, ['ipl_num' => '2-355', 'part_number' => '52350-6', 'log_card' => true, 'units_assy' => '1']);
        $this->createComponent($primary, ['ipl_num' => '2-355A', 'part_number' => '52350-8', 'log_card' => true, 'units_assy' => '1']);
        $this->createComponent($child, ['ipl_num' => '1-1', 'part_number' => 'DUPLICATED-ACTUATOR', 'log_card' => true, 'units_assy' => '1']);
        $pin = $this->createComponent($child, ['ipl_num' => '1-20', 'part_number' => 'PIN-PN', 'name' => 'Pin', 'log_card' => true, 'units_assy' => '1']);

        $row = fn ($component, $position, $serial) => ['component_id' => $component->id, 'manual_id' => $component->manual_id,
            'log_card_position' => $position, 'serial_number' => $serial, 'included' => '1'];

        return [$wo, ['row_type' => 'manual', 'manual_id' => $primary->id, 'log_card_layout' => LogCardChildPositions::LAYOUT],
            $row($left, 'LH', 'ACT-LH'), $row($right, 'RH', 'ACT-RH'), $row($pin, 'LH', 'PIN-LH'), $row($pin, 'RH', 'PIN-RH')];
    }

    private function payload($workorder, array $rows): array
    {
        return ['workorder_id' => $workorder->id, 'component_data' => json_encode($rows)];
    }
}
