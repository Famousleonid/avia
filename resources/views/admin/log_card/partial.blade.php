@php
    $logCardManualSections = collect($logCardManualSections ?? []);
    $hasRows = $logCardManualSections->contains(function ($section) {
        return $section['assyChoiceGroups']->isNotEmpty()
            || $section['groupedComponents']->isNotEmpty()
            || $section['separateComponents']->isNotEmpty();
    });
    $componentData = isset($componentData) && is_array($componentData) ? $componentData : [];
    $hasSavedLogCard = $log_card && !empty($componentData);
    $logCardEditMode = (bool) ($editMode ?? false);
    $renderDraft = !$hasSavedLogCard || $logCardEditMode;
    $logCardTdrReadOnly = (bool) ($logCardTdrAccess['read_only'] ?? false);
    $positionLayout = (bool) ($positionLayout ?? false);
    $legacyActuatorPositions = $legacyActuatorPositions ?? collect();
    $legacyDetailPreviews = $legacyDetailPreviews ?? collect();
    $primaryPositionManualId = (int) (collect($componentData)->firstWhere('log_card_layout', \App\Services\LogCardChildPositions::LAYOUT)['manual_id'] ?? 0);
    $logCardTdrReadOnlyMessage = $logCardTdrAccess['message'] ?? '';
@endphp

<div id="log-card-partial-shell" class="log-card-partial"
     data-workorder-id="{{ $current_wo->id }}"
     data-log-card-id="{{ $log_card->id ?? '' }}"
     data-readonly="{{ $logCardTdrReadOnly ? '1' : '0' }}"
     data-readonly-message="{{ $logCardTdrReadOnlyMessage }}"
     data-state="{{ $renderDraft ? 'draft' : 'saved' }}"
     data-edit-mode="{{ $logCardEditMode ? '1' : '0' }}">
    <script type="application/json" id="log-card-tab-meta">@json($tabMeta)</script>

    <style>
        .log-card-partial tr[data-lc-child-position][hidden] { display: none; }
        .log-card-partial tr[data-lc-child-position] > td:nth-child(2),
        .log-card-partial .lc-saved-child > td:first-child { padding-inline-start: 1.75rem; }
        .log-card-partial .table-scroll-container {
            flex: 1 1 auto;
            min-height: 0;
            max-height: none;
            overflow-y: auto;
        }
        .log-card-partial {
            display: flex;
            flex-direction: column;
            flex: 1 1 auto;
            min-height: 0;
            width: 100%;
        }
        .log-card-partial .table-scroll-container thead th {
            position: sticky;
            top: 0;
            z-index: 5;
            background: var(--bs-table-bg, #031e3a);
        }
        .log-card-partial .lc-option-line {
            display: flex;
            gap: .45rem;
            align-items: flex-start;
        }
        .log-card-partial .lc-option-line .form-check-input {
            margin-top: .15rem;
        }
        .log-card-partial .lc-assy-choice {
            margin-top: 0;
            padding-top: 0;
        }
        .log-card-partial .lc-assy-choice .form-check {
            margin-bottom: .15rem;
        }
        .log-card-partial .lc-assy-choice label {
            cursor: pointer;
        }
        .log-card-partial .lc-inline-input {
            min-width: 130px;
        }
        .log-card-partial .lc-assy-group-options {
            display: grid;
            gap: .35rem;
        }
        .log-card-partial .lc-assy-group-option,
        .log-card-partial .lc-part-line {
            display: grid;
            grid-template-columns: 1.1rem minmax(0, 1fr);
            gap: .45rem;
            align-items: start;
            margin: 0;
        }
        .log-card-partial .lc-assy-group-option {
            cursor: pointer;
        }
        .log-card-partial .lc-part-description {
            grid-column: 2;
        }
        .log-card-partial .lc-assy-group-option .form-check-input {
            margin-top: .2rem;
        }
    </style>

    @if($logCardTdrReadOnly)
        <div class="alert alert-warning py-2 px-3 mt-2 mb-3">
            {{ $logCardTdrReadOnlyMessage }}
        </div>
    @endif

    @if(!$hasRows && !$hasSavedLogCard)
        <p class="text-center text-muted mt-3">{{ __('No components with log_card=1 for the manuals used by this Workorder.') }}</p>
    @elseif($renderDraft)
        <div class="table-responsive table-scroll-container">
            <table class="table table-bordered table-hover dir-table align-middle bg-gradient">
                <thead class="table-dark">
                    <tr>
                        <th class="text-primary text-center" style="width: 86px;">
                            {{ __('Include') }}
                        </th>
                        <th class="text-primary text-center" style="width: 55%;">{{ __('Part Number') }} / {{ __('IPL') }} / {{ __('Description') }}</th>
                        <th class="text-primary text-center">{{ __('Assy') }} ({{ __('IPL') }} / {{ __('Part Number') }})</th>
                    </tr>
                </thead>
                <tbody id="log-card-draft-body">
                    @foreach($logCardManualSections as $manualSection)
                        @include('admin.log_card.partials.draft-manual-rows', [
                            'groupedComponents' => $manualSection['groupedComponents'],
                            'separateComponents' => $manualSection['separateComponents'],
                            'manual' => $manualSection['manual'],
                            'sectionKey' => $manualSection['sectionKey'],
                            'componentData' => $componentData,
                            'orderedComponents' => $manualSection['orderedComponents'],
                            'sectionParentPositions' => (int) $manualSection['manual']->id === ($positionConfig['primary_id'] ?? 0)
                                ? $positionConfig['positions'] : [],
                        ])
                    @endforeach
                </tbody>
            </table>
        </div>
    @else
        <div class="table-responsive table-scroll-container">
            <table class="table table-bordered table-hover dir-table align-middle bg-gradient">
                <thead class="table-dark">
                    <tr>
                        <th class="text-primary text-center">{{ __('Part Number') }} / {{ __('IPL') }} / {{ __('Description') }}</th>
                        <th class="text-primary text-center">{{ __('Serial Number') }}</th>
                        <th class="text-primary text-center">{{ __('Part Number Assy') }}</th>
                        <th class="text-primary text-center">{{ __('ASSY Serial Number') }}</th>
                        <th class="text-primary text-center">{{ __('Reason to Removed') }}</th>
                        <th class="text-primary text-center">{{ __('New Serial Number') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($componentData as $index => $item)
                        @php
                            if (($item['row_type'] ?? '') === 'manual') {
                                $manualLabel = $item['manual_label'] ?? trim((string) (($item['manual_number'] ?? '').' '.($item['manual_title'] ?? '')));
                            } else {
                                $manualLabel = null;
                            }
                        @endphp
                        @if(($item['row_type'] ?? '') === 'manual')
                            <tr class="table-secondary lc-manual-saved-row"
                                data-row-index="{{ $index }}"
                                data-row-type="manual"
                                data-manual-id="{{ $item['manual_id'] ?? '' }}"
                                data-manual-label="{{ $manualLabel }}">
                                <td colspan="6" class="fw-semibold text-dark">
                                    {{ __('Manual') }}: {{ $manualLabel ?: __('Manual') }}
                                </td>
                            </tr>
                            @continue
                        @endif
                        @php
                            $component = $components->firstWhere('id', (int) ($item['component_id'] ?? 0));
                            if (!$component) {
                                continue;
                            }
                            $savedPosition = $item['log_card_position'] ?? '';
                            $legacyPosition = $legacyActuatorPositions->get((int) $component->id);
                            $legacyPreview = $legacyDetailPreviews->get($legacyPosition);
                            $isSavedChild = $savedPosition !== '' && (int) $component->manual_id !== $primaryPositionManualId;
                            $tdrMissing = \App\Services\LogCardChildPositions::missingFromTdr($item);
                            $assemblyId = $item['component_assembly_id'] ?? '';
                            $assyPartNumber = $item['assy_part_number'] ?? '';
                            $assyIplNum = $item['assy_ipl_num'] ?? '';
                            $noAssembly = app(\App\Services\LogCardAssemblyIdentity::class)->isExplicitNoAssembly($item);
                            if (!$noAssembly && !$assyPartNumber && $assemblyId && $component->relationLoaded('assemblies')) {
                                $assembly = $component->assemblies->firstWhere('id', (int) $assemblyId);
                                $assyPartNumber = $assembly->assy_part_number ?? '';
                                $assyIplNum = $assembly->assy_ipl_num ?? $assyIplNum;
                            }
                            if (!$noAssembly && !$assyPartNumber && $component->relationLoaded('assemblies') && $component->assemblies->count() === 1) {
                                $assembly = $component->assemblies->first();
                                $assyPartNumber = $assembly->assy_part_number ?? '';
                                $assyIplNum = $assembly->assy_ipl_num ?? $assyIplNum;
                                $assemblyId = $assembly->id ?? $assemblyId;
                            }
                            if (!$noAssembly && !$assyPartNumber && !empty($component->assy_part_number)) {
                                $assyPartNumber = $component->assy_part_number;
                            }
                        @endphp
                        <tr @class(['lc-saved-row', 'lc-saved-child' => $isSavedChild])
                            data-row-index="{{ $item['_storage_index'] ?? $index }}"
                            data-row-reference="{{ \App\Services\LogCardChildPositions::reference($item) }}"
                            data-component-id="{{ $component->id }}"
                            data-ipl-group="{{ $item['ipl_group'] ?? '' }}"
                            data-manual-part-group-id="{{ $item['manual_part_group_id'] ?? '' }}"
                            data-manual-part-group-option-id="{{ $item['manual_part_group_option_id'] ?? '' }}"
                            data-manual-part-group-choice="{{ $item['manual_part_group_choice'] ?? '' }}"
                            data-assy-selection-explicit="{{ $item['assy_selection_explicit'] ?? '0' }}"
                            data-assy-option-id="{{ $item['assy_option_id'] ?? '' }}"
                            data-component-assembly-id="{{ $assemblyId }}"
                            data-assy-part-number="{{ $assyPartNumber }}"
                            data-assy-ipl-num="{{ $assyIplNum }}"
                            data-units-assy="{{ $item['units_assy'] ?? '' }}"
                            data-unit-index="{{ $item['unit_index'] ?? '' }}">
                            <td>
                                @if(filled($savedPosition) || $legacyPosition)
                                    <span class="fw-semibold me-2">{{ $savedPosition ?: $legacyPosition }}</span>
                                @endif
                                {{ $item['part_number'] ?? $component->part_number }} <span class="lc-ipl text-secondary">({{ $component->ipl_num }})</span> {{ $item['name'] ?? $item['description'] ?? $component->name }}
                                @if(!empty($item['unit_index']) && !empty($item['units_assy']))
                                    <small class="text-muted text-nowrap ms-2">{{ __('Unit') }} {{ $item['unit_index'] }} {{ __('of') }} {{ $item['units_assy'] }}</small>
                                @endif
                            </td>
                            <td>
                                <input type="text"
                                       class="form-control form-control-sm lc-inline-input lc-saved-field"
                                       name="serial_number"
                                       value="{{ $item['serial_number'] ?? '' }}"
                                       @readonly($logCardTdrReadOnly || $tdrMissing)
                                       placeholder="{{ __('Serial Number') }}">
                            </td>
                            <td class="text-start ps-3">
                                @if($assyPartNumber || $assyIplNum)
                                    {{ $assyPartNumber ?: $assyIplNum }}
                                @else
                                    <span class="text-muted">-</span>
                                @endif
                            </td>
                            <td>
                                <input type="text"
                                       class="form-control form-control-sm lc-inline-input lc-saved-field"
                                       name="assy_serial_number"
                                       value="{{ $item['assy_serial_number'] ?? '' }}"
                                       @readonly($logCardTdrReadOnly || $tdrMissing)
                                       placeholder="{{ __('ASSY Serial Number') }}">
                            </td>
                            <td>
                                @php
                                    $savedReasonValue = trim((string) ($item['reason'] ?? ''));
                                    $hasSavedReasonOption = $savedReasonValue !== ''
                                        && $codes->contains(fn ($code) => (string) $code->id === $savedReasonValue);
                                @endphp
                                <select class="form-control form-control-sm lc-inline-input lc-saved-field" name="reason" @disabled($logCardTdrReadOnly || $tdrMissing)>
                                    <option value="">{{ __('Reason') }}</option>
                                    @if($savedReasonValue !== '' && !$hasSavedReasonOption)
                                        <option value="{{ $savedReasonValue }}" selected>{{ $savedReasonValue }}</option>
                                    @endif
                                    @foreach($codes as $c)
                                        <option value="{{ $c->id }}" @selected($savedReasonValue === (string) $c->id)>{{ $c->name }}</option>
                                    @endforeach
                                </select>
                            </td>
                            <td>
                                <input type="text"
                                       class="form-control form-control-sm lc-inline-input lc-saved-field"
                                       name="new_serial_number"
                                       value="{{ $item['new_serial_number'] ?? '' }}"
                                       @readonly($logCardTdrReadOnly)
                                       placeholder="{{ __('New Serial Number') }}">
                            </td>
                        </tr>
                        @if($legacyPreview)
                            <tr class="lc-legacy-actuator-template" data-lc-position-preview="{{ $legacyPosition }}">
                                <td colspan="6" class="ps-4">
                                    <details>
                                        <summary>{{ $legacyPosition }} · {{ __('Internal parts template') }} · {{ $legacyPreview['manual']->number }}</summary>
                                        <dl class="row small mt-2 mb-0">
                                            @foreach($legacyPreview['rows'] as $variants)
                                                <dt class="col-sm-3">{{ $variants->pluck('name')->unique()->implode(' / ') }}</dt>
                                                <dd class="col-sm-9">{{ $variants->pluck('part_number')->unique()->implode(' / ') }}</dd>
                                            @endforeach
                                        </dl>
                                    </details>
                                </td>
                            </tr>
                        @endif
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
