<?php

namespace Tests\Feature;

use App\Models\{Component, ManualPartGroup, ManualPartGroupOption};
use App\Services\PartVariantGrouping;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\{BuildsDomainData, TestCase};

class PartGroupConflictTest extends TestCase
{
    use BuildsDomainData, DatabaseTransactions;

    private function fixture(): array
    {
        $this->actingAs($this->createUserWithRole('Admin'));
        $manual = $this->createManual();
        $parts = collect(range(1, 4))->map(fn ($i) => Component::create(['manual_id' => $manual->id,
            'part_number' => 'CONFLICT-'.$i, 'name' => 'Lock link', 'ipl_num' => '5-'.($i * 10), 'units_assy' => 1]));
        return [$manual, $parts];
    }

    private function payload($parts, array $scopes = ['prl'], string $type = 'alternative_pn'): array
    {
        return ['name' => 'Reviewed alternatives', 'type' => $type, 'applies_to' => $scopes,
            'component_ids' => $parts->pluck('id')->all(), 'default_component_id' => $parts->first()->id];
    }

    public function test_create_rejects_overlap_with_part_and_group_details_without_partial_writes(): void
    {
        [$manual, $parts] = $this->fixture();
        $url = route('manuals.part-groups.store', $manual);
        $id = $this->postJson($url, $this->payload($parts->take(2)))->assertOk()->json('group.id');
        $before = ManualPartGroupOption::count();
        $result = $this->postJson($url, $this->payload($parts->slice(1, 2)))->assertUnprocessable()->assertJsonValidationErrors('component_ids');
        $message = $result->json('errors.component_ids.0');
        foreach (['CONFLICT-2', '5-20', '#'.$id, 'Reviewed alternatives', 'PRL'] as $text) $this->assertStringContainsString($text, $message);
        $this->assertSame(1, ManualPartGroup::where('manual_id', $manual->id)->count());
        $this->assertSame($before, ManualPartGroupOption::count());
        $this->assertCount(2, app(PartVariantGrouping::class)->explicitKeys([$manual->id], 'prl'));
    }

    public function test_disjoint_scopes_and_self_edit_are_allowed_but_scope_expansion_is_rejected(): void
    {
        [$manual, $parts] = $this->fixture();
        $url = route('manuals.part-groups.store', $manual);
        $this->postJson($url, $this->payload($parts->take(2), ['ndt']))->assertOk();
        $payload = $this->payload($parts->take(2), ['paint']);
        $id = $this->postJson($url, $payload)->assertOk()->json('group.id');
        $update = route('manuals.part-groups.update', [$manual, $id]);
        $this->putJson($update, $payload)->assertOk();
        $before = ManualPartGroupOption::where('manual_part_group_id', $id)->get()->toArray();
        $this->putJson($update, array_replace($payload, ['name' => 'Must not save', 'applies_to' => ['paint', 'ndt']]))->assertUnprocessable();
        $this->assertSame('Reviewed alternatives', ManualPartGroup::findOrFail($id)->name);
        $this->assertSame(['paint'], ManualPartGroup::findOrFail($id)->applies_to);
        $this->assertSame($before, ManualPartGroupOption::where('manual_part_group_id', $id)->get()->toArray());
    }

    public function test_editing_members_or_converting_assy_cannot_create_overlap(): void
    {
        [$manual, $parts] = $this->fixture();
        $url = route('manuals.part-groups.store', $manual);
        $this->postJson($url, $this->payload($parts->take(2)))->assertOk();
        $id = $this->postJson($url, $this->payload($parts->slice(2)))->assertOk()->json('group.id');
        $this->putJson(route('manuals.part-groups.update', [$manual, $id]), $this->payload($parts->slice(1, 2)))->assertUnprocessable();
        $this->assertEquals($parts->slice(2)->pluck('id')->all(), ManualPartGroupOption::where('manual_part_group_id', $id)->pluck('component_id')->all());
        // Bundle membership is legitimate and must not be confused with variant identity.
        $assy = $this->postJson($url, $this->payload($parts->take(2), ['prl'], 'assy'))->assertOk()->json('group.id');
        $option = ManualPartGroup::findOrFail($assy)->options()->firstOrFail();
        $coverageIds = $option->coverages()->pluck('id')->all();
        $this->putJson(route('manuals.part-groups.update', [$manual, $assy]), $this->payload($parts->take(2)))->assertUnprocessable();
        $this->assertSame('assy', ManualPartGroup::findOrFail($assy)->type);
        $this->assertNotNull($option->fresh());
        $this->assertEquals($coverageIds, $option->coverages()->pluck('id')->all());
    }

    /** @dataProvider bushingCases */
    public function test_bushing_projection_prevents_hidden_scope_conflicts(string $firstType, array $firstScopes, string $secondType, array $secondScopes): void
    {
        [$manual, $parts] = $this->fixture();
        $url = route('manuals.part-groups.store', $manual);
        $this->postJson($url, $this->payload($parts->take(2), $firstScopes, $firstType))->assertOk();
        $result = $this->postJson($url, $this->payload($parts->slice(1, 2), $secondScopes, $secondType))->assertUnprocessable();
        $this->assertStringContainsString('BUSHING', $result->json('errors.component_ids.0'));
    }

    public static function bushingCases(): array
    {
        return [['oversize', ['paint'], 'oversize', ['ndt']], ['alternative_pn', ['prl'], 'oversize', ['paint']]];
    }

    public function test_deleted_groups_and_options_do_not_block_new_groups_and_existing_overlap_can_be_repaired(): void
    {
        [$manual, $parts] = $this->fixture();
        $url = route('manuals.part-groups.store', $manual);
        $id = $this->postJson($url, $this->payload($parts->take(2)))->assertOk()->json('group.id');
        ManualPartGroup::findOrFail($id)->delete();
        $active = $this->postJson($url, $this->payload($parts->take(2)))->assertOk()->json('group.id');
        ManualPartGroupOption::where('manual_part_group_id', $active)->where('component_id', $parts[1]->id)->firstOrFail()->delete();
        $id = $this->postJson($url, $this->payload($parts->slice(1, 2)))->assertOk()->json('group.id');
        // Simulate an old imported conflict; allow removing it without blocking on the old state.
        ManualPartGroupOption::create(['manual_part_group_id' => $id, 'component_id' => $parts[0]->id, 'part_number' => $parts[0]->part_number]);
        $this->putJson(route('manuals.part-groups.update', [$manual, $id]), $this->payload($parts->slice(1, 2)))->assertOk();
        $this->assertCount(3, app(PartVariantGrouping::class)->explicitKeys([$manual->id], 'prl'));
    }
}
