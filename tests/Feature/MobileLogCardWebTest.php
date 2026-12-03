<?php

namespace Tests\Feature;

use App\Models\Component;
use App\Models\LogCard;
use App\Models\ManualPartGroup;
use App\Models\Workorder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\BuildsDomainData;
use Tests\TestCase;

class MobileLogCardWebTest extends TestCase
{
    use BuildsDomainData;
    use DatabaseTransactions;

    public function test_mobile_workorder_menu_replaces_process_with_log_card_for_allowed_roles(): void
    {
        $workorder = $this->createWorkorder();

        foreach (['Technician', 'Manager', 'Admin', 'Team Leader'] as $role) {
            $this->flushSession();
            $user = $this->createUserWithRole($role, [
                'email' => strtolower($role).'.mobile-log-card.'.uniqid().'@example.test',
            ]);

            $response = $this->actingAs($user)->withSession([
                'auth.version' => (int) $user->auth_version,
                'password_hash_web' => $user->getAuthPassword(),
            ])->get(route('mobile.show', $workorder));

            $response->assertOk()
                ->assertSee(route('mobile.log-card', $workorder), false)
                ->assertSee('bi-card-checklist', false)
                ->assertSee('Log Card', false)
                ->assertDontSee('<span class="menu-label">Process</span>', false);

            $this->get(route('mobile.log-card', $workorder))
                ->assertOk()
                ->assertSee('id="mobileLogCardApp"', false);
        }
    }

    public function test_shipping_paint_and_machining_cannot_see_or_open_mobile_log_card(): void
    {
        $workorder = $this->createWorkorder();

        foreach (['Shipping', 'Paint', 'Machining'] as $role) {
            $this->flushSession();
            $user = $this->createUserWithRole($role, [
                'email' => strtolower($role).'.no-mobile-log-card.'.uniqid().'@example.test',
            ]);

            $this->actingAs($user)
                ->withSession([
                    'auth.version' => (int) $user->auth_version,
                    'password_hash_web' => $user->getAuthPassword(),
                ])
                ->get(route('mobile.show', $workorder))
                ->assertOk()
                ->assertDontSee(route('mobile.log-card', $workorder), false)
                ->assertDontSee('bi-card-checklist', false)
                ->assertDontSee('Log Card', false);

            $this->get(route('mobile.log-card', $workorder))->assertForbidden();
            $this->getJson(route('mobile.log-card.data', $workorder->id))->assertForbidden();
        }
    }

    public function test_mobile_log_card_page_and_shared_data_routes_work_with_web_session_auth(): void
    {
        $technician = $this->createUserWithRole('Technician');
        $workorder = $this->createWorkorder(['user_id' => $technician->id]);
        $component = Component::query()->create([
            'manual_id' => $workorder->unit->manual_id,
            'name' => 'Web Mobile Log Card Part',
            'part_number' => 'WEB-LC-100',
            'ipl_num' => '3-100',
            'log_card' => true,
        ]);

        $this->actingAs($technician)
            ->get(route('mobile.log-card', $workorder))
            ->assertOk()
            ->assertSee('id="mobileLogCardApp"', false)
            ->assertSee('id="mobileLogCardRecognition"', false)
            ->assertSee('id="mobileLogCardRecognitionPhoto"', false)
            ->assertSee('id="mobileLogCardPartNumberWarning"', false)
            ->assertSee('data-retake-recognition', false)
            ->assertSee('data-swap-recognized-numbers', false)
            ->assertSee('Check photographed numbers')
            ->assertSee(route('mobile.log-card.data', $workorder->id), false)
            ->assertDontSee('Log Card Photos')
            ->assertDontSee('id="mobileLogCardGallery"', false)
            ->assertSee('mobile-log-card-shell', false)
            ->assertSee('height: 100dvh;', false)
            ->assertSee('calc(4rem + env(safe-area-inset-bottom, 0px))', false)
            ->assertSee('calc(16px + env(safe-area-inset-left, 0px))', false)
            ->assertSee('calc(16px + env(safe-area-inset-right, 0px))', false)
            ->assertDontSee('mobile-log-card-scroll px-2 pb-3', false)
            ->assertDontSee('data-photo-only', false)
            ->assertDontSee('Photo only')
            ->assertSee('mobile-log-card-heading', false)
            ->assertSee('mobile-log-card-unit', false);

        $this->actingAs($technician)
            ->getJson(route('mobile.log-card.template', $workorder->id))
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('data.groups.0.variants.0.component_id', $component->id);

        $this->actingAs($technician)
            ->postJson(route('mobile.log-card.store', $workorder->id), [
                'rows' => [[
                    'component_id' => $component->id,
                    'serial_number' => 'WEB-SN-001',
                ]],
            ])
            ->assertOk()
            ->assertJsonPath('ok', true);

        $logCard = LogCard::query()->where('workorder_id', $workorder->id)->firstOrFail();

        $this->actingAs($technician)
            ->patchJson(route('mobile.log-card.rows.update', [$logCard->id, 1]), [
                'field' => 'serial_number',
                'value' => 'WEB-SN-002',
            ])
            ->assertOk()
            ->assertJsonPath('data.value', 'WEB-SN-002');
    }

    public function test_mobile_log_card_saves_enabled_assy_and_component_rows_from_their_manuals(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $additionalManual = $this->createManual();
        $primaryManual = $this->createManual(['additional_manual_ids' => [$additionalManual->id]]);
        $workorder = $this->createWorkorder([
            'user_id' => $admin->id,
            'unit_id' => $this->createUnit(['manual_id' => $primaryManual->id])->id,
            'scope_type' => 'full_unit',
        ]);
        $assemblies = [];
        foreach (['D60999' => '2-80A', 'D60983' => '1-230A'] as $partNumber => $ipl) {
            $component = Component::create([
                'manual_id' => $additionalManual->id, 'name' => 'PIN WITH PLATE',
                'part_number' => $partNumber, 'ipl_num' => $ipl, 'units_assy' => 1, 'log_card' => true,
            ]);
            $group = ManualPartGroup::create([
                'manual_id' => $additionalManual->id, 'code' => $partNumber, 'name' => $component->name,
                'type' => ManualPartGroup::TYPE_ASSY, 'behavior' => ManualPartGroup::BEHAVIOR_BUNDLE,
            ]);
            $assemblies[$partNumber] = $group->options()->create([
                'component_id' => $component->id, 'part_number' => $partNumber, 'ipl_num' => $ipl,
            ]);
        }
        $untrackedPin = Component::create([
            'manual_id' => $additionalManual->id, 'name' => 'PIN', 'part_number' => 'D60999-1',
            'ipl_num' => '2-90A', 'units_assy' => 1, 'log_card' => false,
        ]);
        $assemblies['D60999']->coverages()->create(['component_id' => $untrackedPin->id, 'qty' => 1]);
        $bearing = Component::create([
            'manual_id' => $primaryManual->id, 'name' => 'BEARING', 'part_number' => 'QA-LC-BEARING',
            'ipl_num' => '3-100A', 'units_assy' => 2, 'log_card' => true,
        ]);

        $this->actingAs($admin)->withSession([
            'auth.version' => (int) $admin->auth_version,
            'password_hash_web' => $admin->getAuthPassword(),
        ]);
        $template = $this->getJson(route('mobile.log-card.template', [
            'workorderId' => $workorder->id, 'manual_id' => $additionalManual->id,
        ]))->assertOk()->json('data');
        $choices = collect($template['assy_groups'])->flatMap(fn ($group) => $group['choices']);
        $this->assertCount(2, $choices);
        $this->assertFalse($choices->contains('component_id', $untrackedPin->id));
        $rows = [];
        foreach ($assemblies as $partNumber => $option) {
            $choice = $choices->firstWhere('part_number', $partNumber);
            $this->assertSame('assy', $choice['choice_kind']);
            $this->assertSame($option->id, $choice['manual_part_group_option_id']);
            $rows[] = [
                'component_id' => $choice['component_id'], 'manual_id' => $additionalManual->id,
                'included' => '1', 'serial_number' => 'SN-'.$partNumber,
                'manual_part_group_choice' => 'assy', 'manual_part_group_id' => $choice['manual_part_group_id'],
                'manual_part_group_option_id' => $choice['manual_part_group_option_id'], 'assy_selection_explicit' => '0',
            ];
        }
        $this->getJson(route('mobile.log-card.template', $workorder->id))->assertOk()
            ->assertJsonPath('data.separate.1.component_id', $bearing->id)->assertJsonPath('data.separate.1.unit_index', 2);
        $rows[] = [
            'component_id' => $bearing->id, 'manual_id' => $primaryManual->id,
            'included' => '1', 'serial_number' => 'SN-BEARING', 'unit_index' => 2, 'units_assy' => '2',
            'manual_part_group_choice' => 'component', 'assy_selection_explicit' => '1',
        ];
        $this->postJson(route('mobile.log-card.store', $workorder->id), ['rows' => $rows])->assertOk()
            ->assertJsonPath('data.rows_count', 3);

        $card = LogCard::where('workorder_id', $workorder->id)->firstOrFail();
        $saved = collect(json_decode($card->component_data, true))->keyBy('part_number');
        foreach ($assemblies as $partNumber => $option) {
            $row = $saved->get($partNumber);
            $this->assertSame('assy', $row['manual_part_group_choice']);
            $this->assertSame((int) $option->id, (int) $row['manual_part_group_option_id']);
            $this->assertEmpty($row['assy_part_number']);
            $this->assertSame('SN-'.$partNumber, $row['serial_number']);
        }
        $this->assertSame('2', (string) $saved->get($bearing->part_number)['unit_index']);
        $reopenedRows = collect($this->getJson(route('mobile.log-card.data', $workorder->id))->assertOk()->json('data.rows'));
        $this->assertSame(['SN-D60999', 'SN-D60983', 'SN-BEARING'], $reopenedRows->where('kind', 'component')->pluck('serial_number')->sortDesc()->values()->all());
    }

    public function test_mobile_log_card_photo_is_saved_to_logs_only_after_recognition_is_confirmed(): void
    {
        config()->set('services.openai.api_key', 'test-key-not-a-real-secret');
        config()->set('services.openai.model', 'gpt-5.4');
        config()->set('services.openai.retry_attempts', 1);

        Http::fake([
            'https://api.openai.com/v1/responses' => Http::response([
                'output' => [[
                    'type' => 'function_call',
                    'name' => 'extract_nameplate_identifiers',
                    'arguments' => json_encode([
                        'part_numbers' => ['PN-32/100'],
                        'serial_numbers' => ['SN-00042'],
                        'other_identifiers' => [],
                        'confidence' => 'high',
                        'notes' => 'Both labels are clear.',
                    ]),
                ]],
            ]),
        ]);

        $technician = $this->createUserWithRole('Technician');
        $workorder = $this->createWorkorder(['user_id' => $technician->id]);

        $response = $this->actingAs($technician)
            ->post(route('mobile.log-card.photo.store', $workorder), [
                'photo' => UploadedFile::fake()->image('nameplate.png', 120, 80),
                'row_index' => 1,
                'expected_part_number' => 'PN-32/100',
            ], ['Accept' => 'application/json']);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('recognition.part_numbers.0', 'PN-32/100')
            ->assertJsonPath('recognition.serial_numbers.0', 'SN-00042')
            ->assertJsonPath('recognition.confidence', 'high')
            ->assertJsonPath('photo', null)
            ->assertJsonPath('pending_confirmation', true)
            ->assertJsonPath('photo_count', 0);

        $this->assertCount(0, $workorder->fresh()->getMedia('logs'));

        $this->actingAs($technician)
            ->post(route('mobile.log-card.photo.store', $workorder), [
                'photo' => UploadedFile::fake()->image('confirmed-nameplate.png', 120, 80),
                'row_index' => 1,
                'recognize' => 0,
            ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('pending_confirmation', false)
            ->assertJsonPath('photo.id', fn ($id): bool => is_int($id) && $id > 0)
            ->assertJsonPath('photo_count', 1);

        $media = $workorder->fresh()->getMedia('logs')->first();
        $this->assertNotNull($media);
        $this->assertSame('mobile_log_card', $media->getCustomProperty('source'));
        $this->assertSame(1, $media->getCustomProperty('log_card_row_index'));

        Http::assertSent(function (HttpRequest $request): bool {
            $payload = $request->data();
            $image = $payload['input'][0]['content'][1] ?? [];
            $tool = $payload['tools'][0] ?? [];

            return $request->url() === 'https://api.openai.com/v1/responses'
                && ($image['type'] ?? null) === 'input_image'
                && str_starts_with((string) ($image['image_url'] ?? ''), 'data:image/png;base64,')
                && ($image['detail'] ?? null) === 'high'
                && ($tool['name'] ?? null) === 'extract_nameplate_identifiers'
                && ($tool['strict'] ?? false) === true
                && ($payload['store'] ?? null) === false;
        });
    }

    public function test_landscape_jpeg_from_mobile_crop_is_recognized_then_saved_unchanged_after_confirm(): void
    {
        config()->set('services.openai.api_key', 'test-key-not-a-real-secret');
        config()->set('services.openai.retry_attempts', 1);
        Http::fake(['https://api.openai.com/v1/responses' => Http::response([
            'output' => [['type' => 'function_call', 'name' => 'extract_nameplate_identifiers',
                'arguments' => json_encode(['part_numbers' => ['BARE-PN'], 'serial_numbers' => ['UPRIGHT-SN'],
                    'other_identifiers' => [], 'confidence' => 'high', 'notes' => 'Upright plate.'])]],
        ])]);
        $technician = $this->createUserWithRole('Technician');
        $workorder = $this->createWorkorder(['user_id' => $technician->id]);
        $jpeg = UploadedFile::fake()->image('landscape-crop.jpg', 720, 540);
        $bytes = file_get_contents($jpeg->getPathname());
        $hash = hash('sha256', $bytes);
        $send = fn (bool $recognize) => $this->actingAs($technician)->post(route('mobile.log-card.photo.store', $workorder), [
            'photo' => UploadedFile::fake()->createWithContent('landscape-crop.jpg', $bytes),
            'expected_part_number' => 'BARE-PN', 'row_index' => 1, 'recognize' => $recognize ? 1 : 0,
        ], ['Accept' => 'application/json']);
        $send(true)->assertOk()->assertJsonPath('recognition.serial_numbers.0', 'UPRIGHT-SN')
            ->assertJsonPath('pending_confirmation', true)->assertJsonPath('photo_count', 0);
        $this->assertCount(0, $workorder->fresh()->getMedia('logs'));
        Http::assertSent(function (HttpRequest $request) use ($hash): bool {
            $url = $request->data()['input'][0]['content'][1]['image_url'] ?? '';
            return str_starts_with($url, 'data:image/jpeg;base64,')
                && hash('sha256', base64_decode(explode(',', $url, 2)[1])) === $hash;
        });
        $send(false)->assertOk()->assertJsonPath('pending_confirmation', false)->assertJsonPath('photo_count', 1);
        Http::assertSentCount(1);
        $media = $workorder->fresh()->getMedia('logs')->first();
        $this->assertSame($hash, hash_file('sha256', $media->getPath()));
        $dimensions = getimagesize($media->getPath());
        $this->assertSame([720, 540], [$dimensions[0], $dimensions[1]]);
        $this->assertSame('mobile_log_card', $media->getCustomProperty('source'));
        $this->assertSame(1, $media->getCustomProperty('log_card_row_index'));
    }

    public function test_unlabelled_identifier_is_offered_as_serial_candidate_for_selected_part_number(): void
    {
        config()->set('services.openai.api_key', 'test-key-not-a-real-secret');
        config()->set('services.openai.model', 'gpt-5.4');
        config()->set('services.openai.retry_attempts', 1);

        Http::fake([
            'https://api.openai.com/v1/responses' => Http::response([
                'output' => [[
                    'type' => 'function_call',
                    'name' => 'extract_nameplate_identifiers',
                    'arguments' => json_encode([
                        'part_numbers' => ['52103-1101'],
                        'serial_numbers' => [],
                        'other_identifiers' => ['SPP511051'],
                        'confidence' => 'high',
                        'notes' => 'Both engraved identifiers are visible.',
                    ]),
                ]],
            ]),
        ]);

        $technician = $this->createUserWithRole('Technician');
        $workorder = $this->createWorkorder(['user_id' => $technician->id]);

        $this->actingAs($technician)
            ->post(route('mobile.log-card.photo.store', $workorder), [
                'photo' => UploadedFile::fake()->image('piston-axle.png', 120, 80),
                'row_index' => 1,
                'expected_part_number' => '52103-1101',
            ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('recognition.part_numbers.0', '52103-1101')
            ->assertJsonPath('recognition.serial_numbers.0', 'SPP511051');

        Http::assertSent(function (HttpRequest $request): bool {
            $payload = $request->data();
            $prompt = (string) ($payload['input'][0]['content'][0]['text'] ?? '');
            $required = $payload['tools'][0]['parameters']['required'] ?? [];

            return str_contains($prompt, 'Expected row P/N: 52103-1101')
                && str_contains($prompt, 'does not need to have a label')
                && str_contains($prompt, 'serial number may be above the part number or below it')
                && str_contains($prompt, 'separated by a visible gap around the circumference')
                && in_array('other_identifiers', $required, true);
        });
    }

    public function test_mobile_log_card_photo_is_not_saved_when_recognition_is_unavailable_until_confirmed(): void
    {
        config()->set('services.openai.api_key', 'test-key-not-a-real-secret');
        config()->set('services.openai.retry_attempts', 1);
        Http::fake([
            'https://api.openai.com/v1/responses' => Http::response(['error' => ['type' => 'server_error']], 500),
        ]);

        $technician = $this->createUserWithRole('Technician');
        $workorder = $this->createWorkorder(['user_id' => $technician->id]);

        $this->actingAs($technician)
            ->post(route('mobile.log-card.photo.store', $workorder), [
                'photo' => UploadedFile::fake()->image('unreadable-nameplate.png', 120, 80),
            ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('recognition', null)
            ->assertJsonPath('pending_confirmation', true)
            ->assertJsonPath('photo_count', 0);

        $this->assertCount(0, $workorder->fresh()->getMedia('logs'));
    }

    public function test_mobile_log_card_photo_only_skips_nameplate_recognition(): void
    {
        config()->set('services.openai.api_key', 'test-key-not-a-real-secret');
        Http::fake();

        $technician = $this->createUserWithRole('Technician');
        $workorder = $this->createWorkorder(['user_id' => $technician->id]);

        $this->actingAs($technician)
            ->post(route('mobile.log-card.photo.store', $workorder), [
                'photo' => UploadedFile::fake()->image('detail-only.png', 120, 80),
                'recognize' => 0,
            ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('recognition', null)
            ->assertJsonPath('message', 'Log Card photo saved.')
            ->assertJsonPath('pending_confirmation', false)
            ->assertJsonPath('photo_count', 1);

        Http::assertNothingSent();
    }

    public function test_mobile_log_card_rejects_portrait_before_nameplate_recognition(): void
    {
        config()->set('services.openai.api_key', 'test-key-not-a-real-secret');
        Http::fake();

        $technician = $this->createUserWithRole('Technician');
        $workorder = $this->createWorkorder(['user_id' => $technician->id]);

        $this->actingAs($technician)
            ->post(route('mobile.log-card.photo.store', $workorder), [
                'photo' => UploadedFile::fake()->image('portrait-nameplate.png', 80, 120),
            ], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['photo']);

        Http::assertNothingSent();
        $this->assertCount(0, $workorder->fresh()->getMedia('logs'));
    }
}
