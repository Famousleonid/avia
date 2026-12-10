<?php

namespace Tests\Feature;

use App\Models\Component;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\BuildsDomainData;
use Tests\TestCase;

class ManualPartsEffCodeTest extends TestCase
{
    use BuildsDomainData;
    use DatabaseTransactions;

    public function test_bushing_checkbox_needs_no_initial_and_preserves_legacy_initial(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $manual = $this->createManual();
        $this->actingAs($admin)->withSession(['auth.version' => (int) $admin->auth_version,
            'password_hash_web' => $admin->getAuthPassword()]);
        foreach ([null, '3-430D'] as $index => $initial) {
            $part = Component::create(['manual_id' => $manual->id, 'ipl_num' => '3-'.(430 + $index),
                'part_number' => 'FLAG-'.$index, 'name' => 'Bushing', 'is_bush' => false,
                'bush_ipl_num' => $initial]);
            foreach ([true, false, true] as $flag) {
                $this->patchJson(route('components.updateFlags', $part), ['field' => 'is_bush', 'value' => $flag])
                    ->assertOk()->assertJsonPath('value', $flag);
                $this->assertSame($flag, $part->fresh()->is_bush);
                $this->assertSame($initial, $part->fresh()->bush_ipl_num);
            }
        }
    }

    public function test_manual_parts_create_edit_and_table_include_eff_code(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $manual = $this->createManual();

        $createResponse = $this
            ->actingAs($admin)
            ->postJson(route('components.store'), [
                'manual_id' => $manual->id,
                'ipl_num' => '1-10',
                'part_number' => 'PN-100',
                'name' => 'Manual Part With Eff',
                'units_assy' => '2',
                'eff_code' => 'L',
                'np' => true,
                'redirect' => route('manuals.show', ['manual' => $manual, 'tab' => 'parts']),
            ]);

        $createResponse->assertOk();
        $component = Component::query()->where('manual_id', $manual->id)->where('part_number', 'PN-100')->firstOrFail();
        $this->assertSame('L', $component->eff_code);
        $this->assertTrue((bool) $component->np);

        $updateResponse = $this
            ->actingAs($admin)
            ->putJson(route('components.update', $component), [
                'manual_id' => $manual->id,
                'ipl_num' => '1-10',
                'part_number' => 'PN-100',
                'name' => 'Manual Part With Eff',
                'units_assy' => '2',
                'eff_code' => 'R',
                'np' => true,
                'redirect' => route('manuals.show', ['manual' => $manual, 'tab' => 'parts']),
            ]);

        $updateResponse->assertOk();
        $component->refresh();
        $this->assertSame('R', $component->eff_code);
        $this->assertTrue((bool) $component->np);

        $showResponse = $this->actingAs($admin)->get(route('manuals.show', ['manual' => $manual, 'tab' => 'parts']));

        $showResponse->assertOk();
        $html = $showResponse->getContent();
        $this->assertStringContainsString('EFF Code', $html);
        $this->assertStringContainsString('data-eff-code="R"', $html);
        $document = new \DOMDocument();
        $document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);
        $headers = (new \DOMXPath($document))->query('//thead//button[contains(@class,"manual-flag-lock-button")]/span');
        $this->assertSame(['KIT', 'NP', 'Kit_E'], array_map(fn (\DOMNode $node) => trim($node->textContent), iterator_to_array($headers)));
        $this->assertStringContainsString('data-field="np"', $html);

        $jsonResponse = $this->actingAs($admin)->getJson(route('components.showJson', $component));
        $jsonResponse->assertOk();
        $jsonResponse->assertJsonPath('component.np', true);

        $flagResponse = $this->actingAs($admin)->patchJson(route('components.updateFlags', $component), [
            'field' => 'np',
            'value' => false,
        ]);
        $flagResponse->assertOk();
        $flagResponse->assertJsonPath('field', 'np');
        $flagResponse->assertJsonPath('value', false);
        $this->assertFalse((bool) $component->fresh()->np);
    }

    public function test_manual_part_edit_accepts_same_ipl_with_spaced_suffix(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $manual = $this->createManual();
        Component::query()->create([
            'manual_id' => $manual->id,
            'ipl_num' => '13-70',
            'part_number' => 'PN-BASE',
            'name' => 'Base Part',
        ]);
        $component = Component::query()->create([
            'manual_id' => $manual->id,
            'ipl_num' => '13-70 RS',
            'part_number' => 'PN-RS',
            'name' => 'Repair Sleeve',
        ]);

        $response = $this
            ->actingAs($admin)
            ->putJson(route('components.update', $component), [
                'manual_id' => $manual->id,
                'ipl_num' => '13-70 RS',
                'part_number' => 'PN-RS',
                'name' => 'Repair Sleeve Updated',
                'units_assy' => '1',
                'redirect' => route('manuals.show', ['manual' => $manual, 'tab' => 'parts']),
            ]);

        $response->assertOk();
        $response->assertJsonPath('success', true);
        $this->assertSame('Repair Sleeve Updated', $component->fresh()->name);
    }

    public function test_manual_part_delete_can_return_json_for_ajax_table_delete(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $manual = $this->createManual();
        $component = Component::query()->create([
            'manual_id' => $manual->id,
            'ipl_num' => '13-80',
            'part_number' => 'PN-DELETE',
            'name' => 'Part To Delete',
        ]);

        $response = $this
            ->actingAs($admin)
            ->deleteJson(route('components.destroy', $component), [
                'redirect' => route('manuals.show', ['manual' => $manual, 'tab' => 'parts']),
            ]);

        $response->assertOk();
        $response->assertJsonPath('success', true);
        $response->assertJsonPath('component_id', $component->id);
        $this->assertSoftDeleted('components', ['id' => $component->id]);
    }
}
