<?php

namespace Tests\Feature;

use App\Services\EcApprovalPresets;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\{BuildsDomainData, TestCase};

class ScrapReasonsTest extends TestCase
{
    use BuildsDomainData, DatabaseTransactions;

    public function test_shared_scrap_reasons_can_be_updated_by_manager_and_admin_only(): void
    {
        $url = route('scrap-reasons.index');
        $this->getJson($url)->assertUnauthorized();
        $this->actingAs($this->createUserWithRole('Manager'));
        $approval = app(EcApprovalPresets::class)->current();
        $this->getJson($url)->assertOk()->assertJsonCount(8, 'options')->assertJsonPath('revision', 0);
        $first = ['revision' => 0, 'options' => [' Crack detected ', 'Inspection failed']];
        $saved = $this->patchJson($url, $first)->assertOk()->assertExactJson([
            'revision' => 1, 'options' => ['Crack detected', 'Inspection failed'],
        ])->json();
        $this->patchJson($url, $first)->assertConflict()->assertJsonPath('current.revision', 1)
            ->assertJsonPath('current.options', $saved['options']);
        foreach (['Team Leader', 'Technician', 'Paint', 'Admin'] as $role) {
            $this->flushSession();
            $this->actingAs($this->createUserWithRole($role, ['ec_access' => true])->fresh());
            $this->getJson($url)->assertOk()->assertExactJson($saved);
            $field = $this->view('admin.tdr-processes.partials.scrap-reason');
            if ($role !== 'Admin') {
                $field->assertDontSee('data-reason-edit', false);
                $this->patchJson($url, ['revision' => 1, 'options' => []])->assertForbidden();
                continue;
            }
            $field->assertSee('data-reason-edit', false);
            $this->patchJson($url, ['revision' => 1, 'options' => ['Inspection failed', 'New reason']])
                ->assertOk()->assertJsonPath('revision', 2);
        }
        $this->getJson($url)->assertExactJson(['revision' => 2, 'options' => ['Inspection failed', 'New reason']]);
        $this->assertSame($approval, app(EcApprovalPresets::class)->current());
    }

    public function test_invalid_scrap_reasons_cannot_replace_the_list(): void
    {
        $this->actingAs($this->createUserWithRole('Manager'));
        $url = route('scrap-reasons.update');
        foreach ([['   '], ['Crack', ' crack '], ["a\nb"], [str_repeat('x', 251)], range(1, 51)] as $options) {
            $this->patchJson($url, ['revision' => 0, 'options' => $options])->assertUnprocessable();
        }
        $this->getJson($url)->assertJsonPath('revision', 0);
    }
}
