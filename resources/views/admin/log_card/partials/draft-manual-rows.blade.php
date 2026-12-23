@php
    $manual = $manual ?? null;
    $sectionKey = $sectionKey ?? '';
    $nestedPosition = $nestedPosition ?? '';
    $sectionParentPositions = $sectionParentPositions ?? [];
    $childPositionSections = $childPositionSections ?? collect();
    $tdrMissingActuators = $tdrMissingActuators ?? [];
    $manualLabel = trim((string) ($manual->number ?? ''));
    $manualLabel = $manualLabel !== '' ? $manualLabel : __('Manual').' #'.($manual->id ?? '');
    $savedComponentRows = collect(isset($componentData) && is_array($componentData) ? $componentData : [])
        ->filter(fn ($row) => is_array($row)
            && ($row['row_type'] ?? '') !== 'manual'
            && !empty($row['component_id'])
            && ($nestedPosition === '' || ($row['log_card_position'] ?? '') === $nestedPosition));
    $orderedComponents = collect($orderedComponents ?? []);
@endphp

<tr class="table-secondary lc-manual-heading"
    @if($nestedPosition !== '') data-lc-child-position="{{ $nestedPosition }}" hidden @endif
    data-manual-id="{{ $manual->id ?? '' }}"
    data-manual-label="{{ $manualLabel }}">
    <td colspan="3" class="fw-semibold text-dark">
        @if($nestedPosition !== '')
            {{ $nestedPosition }} · {{ __('Internal parts') }} · {{ $manualLabel }}
        @else
            {{ __('Manual') }}: {{ $manualLabel }}
        @endif
    </td>
</tr>

@foreach($orderedComponents as $orderedIndex => $orderedRow)
    @if(($orderedRow['row_type'] ?? '') === 'assy_group')
        @php
            $assyGroup = $orderedRow['assy_group'];
            $choices = collect($assyGroup['choices']);
            $detailNames = $choices->pluck('label')->filter()->unique();
            $sharedDetailName = $nestedPosition !== '' && $detailNames->count() === 1 ? $detailNames->first() : null;
            $parentPosition = \App\Services\LogCardChildPositions::positionForRow($sectionParentPositions, $choices->pluck('ipl_num')->all()) ?? '';
            $position = $sectionParentPositions[$parentPosition] ?? [];
            $parentDescription = $position['description'] ?? null;
            $choicePositions = $choices->mapWithKeys(fn ($choice) => [$choice['choice_key'] =>
                \App\Services\LogCardChildPositions::positionForRow($sectionParentPositions, [$choice['ipl_num']])])->filter();
            $candidatePositions = $choicePositions->unique()->values();
            $missingParentChoices = $candidatePositions->flatMap(fn ($candidate) => $tdrMissingActuators[$candidate] ?? [])->all();
            $tdrPositionMissing = $missingParentChoices !== [] || isset($tdrMissingActuators[$nestedPosition]);
            $baseGroupKey = (string) $assyGroup['group_key'];
            $rowGroupKey = $sectionKey !== '' ? $sectionKey.'_'.$baseGroupKey : $baseGroupKey;
            $savedRowsForGroup = $savedComponentRows->filter(function ($saved) use ($choices) {
                // Several independent rows may share one parent ASSY (including old saved keys).
                // Match the actual component, never the parent group or its former radio-row key.
                return $choices->contains(fn ($choice): bool =>
                    (int) ($saved['component_id'] ?? 0) === (int) $choice['component_id']
                );
            });
            $savedRow = $savedRowsForGroup->count() === 1 ? $savedRowsForGroup->first() : null;
            $selectedChoiceKey = null;
            if ($savedRow) {
                $matchedChoice = $choices->first(fn ($choice) =>
                    (int) $choice['component_id'] === (int) $savedRow['component_id']);
                $selectedChoiceKey = $matchedChoice['choice_key'] ?? null;
            }
            // Single parts need no radio. A new multi-variant row requires an explicit choice.
            if ($choices->count() === 1) $selectedChoiceKey = (string) $choices->first()['choice_key'];
            if ($missingParentChoices !== []) {
                $missingChoices = $choices->filter(fn ($choice) => in_array((int) $choice['component_id'], $missingParentChoices, true));
                if ($missingChoices->count() === 1) {
                    $selectedChoiceKey = (string) $missingChoices->first()['choice_key'];
                } elseif (!$missingChoices->contains('choice_key', $selectedChoiceKey)) {
                    $selectedChoiceKey = null;
                }
            }
        @endphp

        <tr class="lc-assy-group-row"
            @if($parentPosition !== '') data-lc-parent-position="{{ $parentPosition }}" @endif
            @if($parentPosition === '' && $candidatePositions->isNotEmpty()) data-lc-parent-choices @endif
            @if($nestedPosition !== '') data-lc-child-position="{{ $nestedPosition }}" hidden @endif
            @if($tdrPositionMissing) data-lc-tdr-missing="1" @endif
            data-manual-id="{{ $manual->id ?? '' }}"
            data-manual-label="{{ $manualLabel }}">
            <td class="text-center">
                <input type="checkbox"
                       class="form-check-input lc-include-checkbox"
                       name="lc_include[{{ $rowGroupKey }}]"
                       value="1"
                       data-group-key="{{ $rowGroupKey }}"
                       data-ipl-group="{{ $baseGroupKey }}"
                       @checked($tdrPositionMissing || $savedRowsForGroup->isNotEmpty())
                       @disabled($logCardTdrReadOnly || $tdrPositionMissing)>
            </td>
            <td>
                @if($savedRowsForGroup->count() > 1)
                    <div class="small text-warning">{{ __('Multiple variants were saved. Select the one to keep before saving.') }}</div>
                @endif
                @if($sharedDetailName)
                    <div class="fw-semibold">{{ $sharedDetailName }}</div>
                @endif
                <div class="lc-assy-group-options" @if($choices->count() > 1) role="radiogroup" aria-label="{{ __('Select a part') }}" @endif>
                    @foreach($choices as $choice)
                        <label class="lc-assy-group-option">
                            <input type="{{ $choices->count() > 1 ? 'radio' : 'hidden' }}"
                                   class="form-check-input lc-assy-group-radio"
                                   name="lc_selected_component[{{ $rowGroupKey }}]"
                                   value="{{ $choice['component_id'] }}"
                                   data-component-id="{{ $choice['component_id'] }}"
                                   @if($choicePositions->has($choice['choice_key']))
                                       data-lc-choice-position="{{ $choicePositions->get($choice['choice_key']) }}"
                                   @endif
                                   data-ipl-group="{{ $baseGroupKey }}"
                                   data-manual-part-group-id="{{ $choice['manual_part_group_id'] ?? '' }}"
                                   data-manual-part-group-option-id="{{ $choice['manual_part_group_option_id'] ?? '' }}"
                                   data-part-group-choice="{{ $choice['choice_kind'] }}"
                                   data-assy-part-number="{{ $choice['assy_part_number'] }}"
                                   data-assy-ipl-num="{{ $choice['assy_ipl_num'] }}"
                                   @checked($selectedChoiceKey === (string) $choice['choice_key'])
                                   @disabled($logCardTdrReadOnly || ($missingParentChoices !== [] && !in_array((int) $choice['component_id'], $missingParentChoices, true)))>
                            <span class="lc-part-description">
                                <strong>{{ $choice['part_number'] }}</strong>
                                @if(filled($choice['ipl_num']))
                                    <span class="lc-ipl text-secondary">({{ $choice['ipl_num'] }})</span>
                                @endif
                                @unless($sharedDetailName) {{ $parentDescription ?? $choice['label'] }} @endunless
                                @if($parentPosition !== '' && $parentDescription === null && ($position['show_label'] ?? true))
                                    <small class="text-muted text-nowrap ms-2">{{ $parentPosition }}</small>
                                @endif
                            </span>
                        </label>
                    @endforeach
                </div>
            </td>
            <td class="text-start ps-3">
                @foreach($choices as $choice)
                    @php
                        $assemblyChoices = collect($choice['assembly_choices'] ?? []);
                        $selectedAssemblyGroup = (int) (($savedRow && (int) ($savedRow['component_id'] ?? 0) === (int) $choice['component_id'])
                            ? ($savedRow['manual_part_group_id'] ?? $choice['manual_part_group_id']) : $choice['manual_part_group_id']);
                        $selectedAssemblyOption = $savedRow && (int) ($savedRow['component_id'] ?? 0) === (int) $choice['component_id']
                            ? (int) ($savedRow['assy_option_id'] ?? 0) : 0;
                        if ($assemblyChoices->count() === 1 && !($savedRow && app(\App\Services\LogCardAssemblyIdentity::class)->isExplicitNoAssembly($savedRow))) {
                            $selectedAssemblyOption = (int) $assemblyChoices->first()['option_id'];
                        }
                        $hasSelectedAssembly = $assemblyChoices->contains(fn ($candidate) => $selectedAssemblyOption > 0
                            ? $selectedAssemblyOption === (int) $candidate['option_id']
                            : ($savedRow && $selectedAssemblyGroup === (int) $candidate['group_id'] && ($savedRow['assy_part_number'] ?? '') === $candidate['part_number']));
                    @endphp
                    <div class="lc-group-assy-choice {{ $selectedChoiceKey !== (string) $choice['choice_key'] ? 'd-none' : '' }}"
                         data-component-id="{{ $choice['component_id'] }}">
                        @if($assemblyChoices->isNotEmpty())
                            <label class="small text-muted mb-1" for="lc-assy-{{ $rowGroupKey }}-{{ $choice['component_id'] }}">{{ __('ASSY') }}</label>
                            <select id="lc-assy-{{ $rowGroupKey }}-{{ $choice['component_id'] }}"
                                    class="form-select form-select-sm lc-group-assy-select"
                                    data-component-id="{{ $choice['component_id'] }}" @disabled($logCardTdrReadOnly)>
                                <option value="" @selected(!$hasSelectedAssembly)>{{ __('Select ASSY') }}</option>
                                @foreach($assemblyChoices as $assemblyChoice)
                                    <option value="{{ $assemblyChoice['option_id'] }}"
                                            data-group-id="{{ $assemblyChoice['group_id'] }}"
                                            data-assy-part-number="{{ $assemblyChoice['part_number'] }}"
                                            data-assy-ipl-num="{{ $assemblyChoice['ipl_num'] }}"
                                            @selected($selectedAssemblyOption > 0
                                                ? $selectedAssemblyOption === (int) $assemblyChoice['option_id']
                                                : ($savedRow && $selectedAssemblyGroup === (int) $assemblyChoice['group_id'] && ($savedRow['assy_part_number'] ?? '') === $assemblyChoice['part_number']))>
                                        {{ $assemblyChoice['ipl_num'] }} / {{ $assemblyChoice['part_number'] }}
                                    </option>
                                @endforeach
                            </select>
                        @elseif(($choice['choice_kind'] ?? '') === '' && $choice['component']->assemblies->isNotEmpty())
                            <select name="lc_selected_assembly[{{ $rowGroupKey }}_{{ $choice['component_id'] }}]"
                                    class="form-select form-select-sm lc-assy-select"
                                    data-component-id="{{ $choice['component_id'] }}" @disabled($logCardTdrReadOnly)>
                                @foreach($choice['component']->assemblies as $assembly)
                                    <option value="{{ $assembly->id }}" data-assy-part-number="{{ $assembly->assy_part_number }}"
                                            data-assy-ipl-num="{{ $assembly->assy_ipl_num }}" data-units-assy="{{ $assembly->units_assy }}"
                                            @selected((int) ($savedRow['component_assembly_id'] ?? 0) === (int) $assembly->id)>
                                        {{ $assembly->assy_ipl_num ?: '-' }} / {{ $assembly->assy_part_number ?: '-' }}
                                    </option>
                                @endforeach
                            </select>
                        @else
                            <span class="small">{{ $choice['assy_ipl_num'] }}{{ $choice['assy_part_number'] ? ' / '.$choice['assy_part_number'] : '—' }}</span>
                        @endif
                    </div>
                @endforeach
                @if($candidatePositions->isNotEmpty() || $nestedPosition !== '')
                    @include('admin.log_card.partials.position-serial')
                @endif
            </td>
        </tr>
        @foreach($candidatePositions as $candidatePosition)
            @php
                $childPositionSection = $childPositionSections->get($sectionParentPositions[$candidatePosition]['child_id']);
            @endphp
            @if(!empty($childPositionSection['orderedComponents']) && $childPositionSection['orderedComponents']->isNotEmpty())
                @include('admin.log_card.partials.draft-manual-rows', [
                    'manual' => $childPositionSection['manual'],
                    'sectionKey' => $childPositionSection['sectionKey'].'_'.$candidatePosition,
                    'orderedComponents' => $childPositionSection['orderedComponents'],
                    'sectionParentPositions' => [],
                    'nestedPosition' => $candidatePosition,
                ])
            @endif
        @endforeach
        @continue
    @endif

    @php
        $isMultipleUnit = ($orderedRow['row_type'] ?? '') === 'unit';
        $component = $orderedRow['component'];
        if ($isMultipleUnit) {
            $unitRow = $orderedRow['unit_row'];
            $unitIndex = (int) ($unitRow['unit_index'] ?? 0);
            $unitsAssy = (int) ($unitRow['units_assy'] ?? 0);
            $separateIndex = (int) ($orderedRow['separate_index'] ?? $orderedIndex);
            $rowGroupKey = $sectionKey !== ''
                ? $sectionKey.'_separate_'.$separateIndex
                : 'separate_'.$separateIndex;
            $iplGroup = '';
            $savedRow = $savedComponentRows->first(function ($saved) use ($component, $unitIndex) {
                return (int) ($saved['component_id'] ?? 0) === (int) $component->id
                    && (int) ($saved['unit_index'] ?? 0) === $unitIndex;
            });
        } else {
            $componentDataRow = $orderedRow['component_data_row'];
            $group = $orderedRow['group'];
            $groupIndex = (string) ($orderedRow['group_index'] ?? '');
            $rowGroupKey = $sectionKey !== '' ? $sectionKey.'_'.$groupIndex : $groupIndex;
            $iplGroup = (string) ($group['ipl_group'] ?? '');
            $unitIndex = 0;
            $unitsAssy = 0;
            $savedRow = $savedComponentRows->first(function ($row) use ($component) {
                return (int) ($row['component_id'] ?? 0) === (int) $component->id
                    && empty($row['unit_index']);
            });
        }

        $parentPosition = \App\Services\LogCardChildPositions::positionForRow($sectionParentPositions, [$component->ipl_num], $unitIndex) ?? '';
        $position = $sectionParentPositions[$parentPosition] ?? [];
        $parentDescription = $position['description'] ?? null;
        $childPositionSection = $childPositionSections->get($position['child_id'] ?? null);
        $tdrPositionMissing = isset($tdrMissingActuators[$parentPosition ?: $nestedPosition]);

        $assemblyRows = ($component->relationLoaded('assemblies') ? $component->assemblies : collect())
            ->filter(function ($assembly) {
                return filled($assembly->assy_part_number ?? null)
                    || filled($assembly->assy_ipl_num ?? null);
            })
            ->values();
        $savedAssemblyId = (int) ($savedRow['component_assembly_id'] ?? 0);
        $defaultAssemblyId = $assemblyRows->contains('id', $savedAssemblyId)
            ? $savedAssemblyId
            : ($assemblyRows->first()->id ?? null);
        $componentInputName = 'lc_selected_component['.$rowGroupKey.']';
        $assemblyInputName = $isMultipleUnit
            ? 'lc_selected_assembly['.$rowGroupKey.']'
            : 'lc_selected_assembly['.$rowGroupKey.'_'.$component->id.']';
        $unitAssemblyChoices = collect($isMultipleUnit ? ($unitRow['assembly_choices'] ?? []) : []);
        $unitAssemblyOptionId = (int) ($savedRow['assy_option_id'] ?? 0);
        if ($unitAssemblyChoices->count() === 1
            && !($savedRow && app(\App\Services\LogCardAssemblyIdentity::class)->isExplicitNoAssembly($savedRow))) {
            $unitAssemblyOptionId = (int) $unitAssemblyChoices->first()['option_id'];
        }
        $hasUnitAssembly = $unitAssemblyChoices->contains('option_id', $unitAssemblyOptionId);
    @endphp

    <tr data-manual-id="{{ $manual->id ?? '' }}" data-manual-label="{{ $manualLabel }}"
        @if($parentPosition !== '') data-lc-parent-position="{{ $parentPosition }}" @endif
        @if($tdrPositionMissing) data-lc-tdr-missing="1" @endif
        @if($nestedPosition !== '') data-lc-child-position="{{ $nestedPosition }}" hidden @endif>
        <td class="text-center">
            <input type="checkbox"
                   class="form-check-input lc-include-checkbox"
                   name="lc_include[{{ $rowGroupKey }}]"
                   value="1"
                   data-component-id="{{ $component->id }}"
                   data-group-key="{{ $rowGroupKey }}"
                   @if(!$isMultipleUnit) data-ipl-group="{{ $iplGroup }}" @endif
                   @checked($tdrPositionMissing || (bool) $savedRow)
                   @disabled($logCardTdrReadOnly || $tdrPositionMissing)>
        </td>
        <td>
            <input type="hidden"
                   name="{{ $componentInputName }}"
                   value="{{ $component->id }}"
                   @if($isMultipleUnit)
                       data-unit-index="{{ $unitIndex }}"
                       data-units-assy="{{ $unitsAssy }}"
                   @else
                       data-ipl-group="{{ $iplGroup }}"
                   @endif>
            <div class="lc-part-line">
                <span class="lc-part-description">
                    {{ $component->part_number }} <span class="lc-ipl text-secondary">({{ $component->ipl_num }})</span> {{ $parentDescription ?? $component->name }}
                    @if($parentPosition !== '' && $parentDescription === null && ($position['show_label'] ?? true))
                        <small class="text-muted text-nowrap ms-2">{{ $parentPosition }}</small>
                    @endif
                    @if($isMultipleUnit)
                        <small class="text-muted text-nowrap ms-2">{{ __('Unit') }} {{ $unitIndex }} {{ __('of') }} {{ $unitsAssy }}</small>
                    @endif
                </span>
            </div>
        </td>
        <td class="text-start ps-3">
            @if($unitAssemblyChoices->isNotEmpty())
                <div class="lc-assy-choice" data-component-id="{{ $component->id }}">
                    <select class="form-select form-select-sm lc-unit-assy-select"
                            aria-label="{{ __('ASSY') }} — {{ __('Unit') }} {{ $unitIndex }}"
                            data-component-id="{{ $component->id }}" @disabled($logCardTdrReadOnly)>
                        <option value="" @selected(!$hasUnitAssembly)>{{ __('Select ASSY') }}</option>
                        @foreach($unitAssemblyChoices as $assemblyChoice)
                            <option value="{{ $assemblyChoice['option_id'] }}"
                                    data-group-id="{{ $assemblyChoice['group_id'] }}"
                                    data-assy-part-number="{{ $assemblyChoice['part_number'] }}"
                                    data-assy-ipl-num="{{ $assemblyChoice['ipl_num'] }}"
                                    @selected($unitAssemblyOptionId === (int) $assemblyChoice['option_id'])>
                                {{ $assemblyChoice['ipl_num'] }} / {{ $assemblyChoice['part_number'] }}
                            </option>
                        @endforeach
                    </select>
                </div>
            @elseif($assemblyRows->isNotEmpty())
                <div class="lc-assy-choice" data-component-id="{{ $component->id }}">
                    @if($assemblyRows->count() > 1)
                        <select class="form-control form-control-sm lc-inline-input lc-assy-select"
                                name="{{ $assemblyInputName }}"
                                data-component-id="{{ $component->id }}"
                                @disabled($logCardTdrReadOnly)>
                            @foreach($assemblyRows as $assembly)
                                <option value="{{ $assembly->id }}"
                                        data-component-id="{{ $component->id }}"
                                        data-assy-part-number="{{ $assembly->assy_part_number }}"
                                        data-assy-ipl-num="{{ $assembly->assy_ipl_num }}"
                                        data-units-assy="{{ $assembly->units_assy }}"
                                        @selected((int) $defaultAssemblyId === (int) $assembly->id)>
                                    {{ $assembly->assy_ipl_num ?: '-' }} / {{ $assembly->assy_part_number ?: '-' }}
                                </option>
                            @endforeach
                        </select>
                    @else
                        @php $assembly = $assemblyRows->first(); @endphp
                        <input type="hidden"
                               name="{{ $assemblyInputName }}"
                               value="{{ $assembly->id }}"
                               data-component-id="{{ $component->id }}"
                               data-assy-part-number="{{ $assembly->assy_part_number }}"
                               data-assy-ipl-num="{{ $assembly->assy_ipl_num }}"
                               data-units-assy="{{ $assembly->units_assy }}">
                        <div class="small text-muted">{{ $assembly->assy_ipl_num ?: '-' }} / {{ $assembly->assy_part_number ?: '-' }}</div>
                    @endif
                </div>
            @else
                <span class="text-muted">-</span>
            @endif
            @if($parentPosition !== '' || $nestedPosition !== '')
                @include('admin.log_card.partials.position-serial')
            @endif
        </td>
    </tr>
    @if($parentPosition !== '' && !empty($childPositionSection['orderedComponents']) && $childPositionSection['orderedComponents']->isNotEmpty())
        @include('admin.log_card.partials.draft-manual-rows', [
            'manual' => $childPositionSection['manual'],
            'sectionKey' => $childPositionSection['sectionKey'].'_'.$parentPosition,
            'orderedComponents' => $childPositionSection['orderedComponents'],
            'sectionParentPositions' => [],
            'nestedPosition' => $parentPosition,
        ])
    @endif
@endforeach
