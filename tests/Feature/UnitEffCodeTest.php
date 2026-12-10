<?php

namespace Tests\Feature;

use App\Models\Unit;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\BuildsDomainData;
use Tests\TestCase;

class UnitEffCodeTest extends TestCase
{
    use BuildsDomainData;
    use DatabaseTransactions;

    public function test_general_manual_save_preserves_both_unit_sides(): void
    {
        $this->actingAs($this->createUserWithRole('Admin'));
        $manual = $this->createManual();
        $left = $this->createUnit(['manual_id' => $manual->id, 'eff_code' => 'L']);
        $right = $this->createUnit(['manual_id' => $manual->id, 'eff_code' => 'R']);

        $this->put(route('manuals.update', $manual), [
            'number' => $manual->number,
            'title' => 'Updated manual title',
            'revision_date' => $manual->revision_date,
            'builders_id' => $manual->builders_id,
            'scopes_id' => $manual->scopes_id,
            'lib' => $manual->lib,
            'planes_id' => $manual->planes_id,
            'units' => [$left->part_number, $right->part_number],
            'unit_names' => ['Updated LH name', 'Updated RH name'],
            'eff_code' => null,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame('L', $left->fresh()->eff_code);
        $this->assertSame('R', $right->fresh()->eff_code);
        $this->assertSame('Updated LH name', $left->fresh()->name);
        $this->assertSame('Updated RH name', $right->fresh()->name);
    }

    public function test_other_unit_editors_ignore_missing_empty_and_changed_eff_codes(): void
    {
        $this->actingAs($this->createUserWithRole('Admin'));
        $unit = $this->createUnit(['eff_code' => 'L']);
        foreach ([[], ['eff_code' => null], ['eff_code' => ''], ['eff_code' => 'R']] as $attempt) {
            $payload = $attempt + [
                'part_number' => $unit->part_number,
                'manual_id' => $unit->manual_id,
                'verified' => true,
                'name' => 'Single edit',
            ];
            $this->patchJson(route('units.updateSingle', $unit), $payload)
                ->assertOk()->assertJsonPath('eff_code', 'L');
            $this->assertSame('L', $unit->fresh()->eff_code);
            $this->assertSame('Single edit', $unit->fresh()->name);

            $payload['name'] = 'Library edit';
            $this->put(route('library.units.update', $unit), $payload)
                ->assertRedirect()->assertSessionHasNoErrors();
            $this->assertSame('L', $unit->fresh()->eff_code);
            $this->assertSame('Library edit', $unit->fresh()->name);
        }
    }

    public function test_manual_components_editor_can_set_clear_and_preserve_eff_code(): void
    {
        $this->actingAs($this->createUserWithRole('Admin'));
        $unit = $this->createUnit(['eff_code' => 'L']);
        foreach ([['eff_code' => 'R'], [], ['eff_code' => ''], ['eff_code' => 'L']] as $change) {
            $expected = array_key_exists('eff_code', $change)
                ? ($change['eff_code'] ?: null) : $unit->fresh()->eff_code;
            $this->postJson(route('units.update', $unit->manual_id), [
                'part_numbers' => [$change + [
                    'part_number' => $unit->part_number,
                    'verified' => true,
                ]],
            ])->assertOk()->assertJsonPath('success', true);
            $this->assertSame($expected, $unit->fresh()->eff_code);
        }
    }

    public function test_manual_components_editor_rejects_non_side_eff_codes(): void
    {
        $this->actingAs($this->createUserWithRole('Admin'));
        $unit = $this->createUnit(['eff_code' => 'L']);

        foreach (['LH', 'A', '980', 'L/R'] as $effCode) {
            $this->postJson(route('units.update', $unit->manual_id), ['part_numbers' => [[
                'part_number' => $unit->part_number, 'eff_code' => $effCode,
            ]]])->assertUnprocessable()->assertJsonValidationErrors('part_numbers.0.eff_code');
        }

        $this->assertSame('L', $unit->fresh()->eff_code);
    }

    public function test_quick_create_does_not_accept_eff_code(): void
    {
        $this->actingAs($this->createUserWithRole('Admin'));
        $manual = $this->createManual();
        $response = $this->withHeader('X-Requested-With', 'XMLHttpRequest')
            ->postJson(route('units.store'), [
                'manual_id' => $manual->id,
                'part_number' => 'EFF-CREATE-' . uniqid(),
                'eff_code' => 'R',
            ])->assertCreated();
        $this->assertNull(Unit::findOrFail($response->json('id'))->eff_code);
    }
}
