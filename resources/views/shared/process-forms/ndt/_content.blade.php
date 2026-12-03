{{--
    Контент NDT формы (tdr-processes).
    Переменные: ndt_processes, ndt_components, ndt1_name_id..ndt8_name_id, manuals, current_wo
    formConfig: ndt_table_rows (default 17)
--}}
@php
    $ndt_processes_by_id = [];
    if (isset($ndt_processes) && is_iterable($ndt_processes)) {
        foreach ($ndt_processes as $process) {
            $ndt_processes_by_id[$process->process_names_id] = $process;
        }
    }
    if (!empty($ndt_use_selected_specifications)) {
        $ndt_processes_by_id = collect($ndt_processes ?? [])->groupBy('process_names_id')
            ->map(fn ($specs) => (object) ['process' => $specs->pluck('process')->unique()->implode("\n")])->all();
    }
    $totalRows = $formConfig['ndt_table_rows'] ?? 17;
    $dataRows = isset($ndt_components) ? count($ndt_components) : (isset($table_data) ? count($table_data) : 0);
    $emptyRows = max(0, $totalRows - $dataRows);
    $rowIndex = 1;
@endphp

<div class="parent mt-3">
    <div class="div1">
        <div class="text-start fs-7 ndt-process-label"><strong>MAGNETIC PARTICLE AS PER:</strong></div>
        <div class="row ndt-process-row">
            <div class="col-1 fs-7">#1</div>
            <div class="col-10 border-b">
                @if(isset($ndt_processes_by_id[$ndt1_name_id ?? null]))
                    @include('shared.process-forms._process-text', ['text' => $ndt_processes_by_id[$ndt1_name_id]->process, 'description' => ''])
                @endif
            </div>
        </div>
        <div class="text-start fs-75 ndt-process-label"><strong>LIQUID/FLUID PENETRANT AS PER:</strong></div>
        <div class="row ndt-process-row">
            <div class="col-1 fs-7">#4</div>
            <div class="col-10 border-b">
                @if(isset($ndt_processes_by_id[$ndt4_name_id ?? null]))
                    @include('shared.process-forms._process-text', ['text' => $ndt_processes_by_id[$ndt4_name_id]->process, 'description' => ''])
                @endif
            </div>
        </div>
        <div class="text-start fs-7 ndt-process-label"><strong>ULTRASOUND AS PER:</strong></div>
        <div class="row ndt-process-row">
            <div class="col-1 fs-7">#7</div>
            <div class="col-10 border-b">
                @if(isset($ndt_processes_by_id[$ndt7_name_id ?? null]))
                    @include('shared.process-forms._process-text', ['text' => $ndt_processes_by_id[$ndt7_name_id]->process, 'description' => ''])
                @endif
            </div>
        </div>
    </div>
    <div class="div2">
        <div class="row ndt-process-row-tall mt-4">
            <div class="col-1 fs-7">#2</div>
            <div class="col-10 border-b">
                @if(isset($ndt_processes_by_id[$ndt2_name_id ?? null]))
                    @include('shared.process-forms._process-text', ['text' => $ndt_processes_by_id[$ndt2_name_id]->process, 'description' => ''])
                @endif
            </div>
        </div>
        <div class="row ndt-process-row-tall mt-4">
            <div class="col-1 fs-7">#5</div>
            <div class="col-10 border-b">
                @if(isset($ndt_processes_by_id[$ndt5_name_id ?? null]))
                    @include('shared.process-forms._process-text', ['text' => $ndt_processes_by_id[$ndt5_name_id]->process, 'description' => ''])
                @endif
            </div>
        </div>
        <div class="row ndt-process-row mt-4">
            <div class="col-1 fs-7">#8</div>
            <div class="col-10 border-b">
                @if(isset($ndt_processes_by_id[$ndt8_name_id ?? null]))
                    @include('shared.process-forms._process-text', ['text' => $ndt_processes_by_id[$ndt8_name_id]->process, 'description' => ''])
                @endif
            </div>
        </div>
    </div>
    <div class="div3">
        <div class="row ndt-process-row-tall mt-4">
            <div class="col-1 fs-7">#3</div>
            <div class="col-10 border-b">
                @if(isset($ndt_processes_by_id[$ndt3_name_id ?? null]))
                    @include('shared.process-forms._process-text', ['text' => $ndt_processes_by_id[$ndt3_name_id]->process, 'description' => ''])
                @endif
            </div>
        </div>
        <div class="text-start ms-3 fs-7 ndt-process-label"><strong>EDDY CURRENT AS PER:</strong></div>
        <div class="row ndt-process-row">
            <div class="col-1 fs-7 text-end">#6</div>
            <div class="col-10 border-b">
                @if(isset($ndt_processes_by_id[$ndt6_name_id ?? null]))
                    @include('shared.process-forms._process-text', ['text' => $ndt_processes_by_id[$ndt6_name_id]->process, 'description' => ''])
                @endif
            </div>
        </div>
        <div class="row ndt-process-row-cmm mt-2">
            <div class="col-4 fs-7 text-end mt-3"><strong>CMM No:</strong></div>
            <div class="col-8 border-all">
                @foreach($manuals as $manual)
                    @if($manual->id == ($manual_id ?? $current_wo->unit->manual_id))
                        <h6 class="text-center mt-3"><strong>{{ format_cmm_number($manual->number) }}</strong></h6>
                    @endif
                @endforeach
            </div>
        </div>
    </div>
</div>

<div class="page table-header">
    <div class="row mt-2">
        <div class="col-1 border-l-t-b pt-2 details-row text-center"><h6 class="fs-75">ITEM No.</h6></div>
        <div class="col-3 border-l-t-b pt-2 details-row text-center"><h6 class="fs-75">Part No</h6></div>
        <div class="col-3 border-l-t-b pt-2 details-row text-center"><h6 class="fs-75">DESCRIPTION</h6></div>
        <div class="col-2 border-l-t-b pt-2 details-row text-center"><h6 class="fs-75">PROCESS No.</h6></div>
        <div class="col-1 border-l-t-b pt-2 details-row text-center"><h6 class="fs-75">QTY</h6></div>
        <div class="col-1 border-l-t-b pt-2 details-row text-center"><h6 class="fs-75">ACCEPT</h6></div>
        <div class="col-1 border-all pt-2 details-row text-center"><h6 class="fs-75">REJECT</h6></div>
    </div>
</div>
<div class="page ndt-data-container">
    @if(isset($ndt_components))
        @foreach($ndt_components as $component)
            @php
                $pn = $component->processName;
                $isUsMeasurement = \App\Models\ProcessName::normalizedNameKey($pn->identityName()) === 'usmeasurement';
                if ($pn->identityName() === 'Eddy Current Test') {
                    $processNumbers = ['6'];
                } elseif ($pn->identityName() === 'BNI') {
                    $processNumbers = ['5'];
                } elseif (strpos($pn->identityName(), 'NDT-') === 0) {
                    $processNumbers = [substr($pn->identityName(), 4)];
                } else {
                    $processNumbers = [substr($pn->identityName(), -1)];
                }
                if ($component->plus_process) {
                    $plusProcessIds = explode(',', $component->plus_process);
                    foreach ($plusProcessIds as $plusProcessId) {
                        $plusProcessName = \App\Models\ProcessName::find($plusProcessId);
                        if ($plusProcessName) {
                            if ($plusProcessName->identityName() === 'Eddy Current Test') {
                                $processNumbers[] = '6';
                            } elseif ($plusProcessName->identityName() === 'BNI') {
                                $processNumbers[] = '5';
                            } elseif (strpos($plusProcessName->identityName(), 'NDT-') === 0) {
                                $processNumbers[] = substr($plusProcessName->identityName(), 4);
                            } else {
                                $processNumbers[] = substr($plusProcessName->identityName(), -1);
                            }
                        }
                    }
                }
                sort($processNumbers);
                $usMeasurementText = '';
                if ($isUsMeasurement) {
                    $selectedIds = \App\Models\TdrProcess::normalizeStoredProcessIds($component->processes);
                    $selectedProcesses = \App\Models\Process::whereIn('id', $selectedIds)->get()->keyBy('id');
                    $usMeasurementText = collect($selectedIds)->map(fn ($id) => $selectedProcesses->get($id)?->process)->filter()->implode("\n");
                }
            @endphp
            <div class="row fs-8 data-row-ndt {{ $isUsMeasurement ? 'data-row-us-measurement' : '' }}" data-row-index="{{ $rowIndex }}">
                <div class="col-1 border-l-b details-row text-center" style="min-height: 32px; height: auto">{{ $component->tdr->component->ipl_num }}</div>
                <div class="col-3 border-l-b details-row text-center" style="min-height: 32px; height: auto; line-height: 1">
                    {{ $component->tdr->component->part_number }}
                    @if($component->tdr->serial_number)<br>SN {{ $component->tdr->serial_number }}@endif
                </div>
                <div class="col-3 border-l-b details-row text-center" style="min-height: 32px; height: auto; line-height: 1; flex-direction: column">
                    <span>{{ $component->tdr->component->name }}</span>
                    @if($component->description)<span class="process-description">{{ $component->description }}</span>@endif
                </div>
                <div class="col-2 border-l-b details-row text-center" style="min-height: 32px; height: auto">
                    @if($isUsMeasurement)
                        <span style="white-space: pre-line; overflow-wrap: anywhere">{{ $usMeasurementText }}</span>
                    @else
                        {{ implode(' / ', $processNumbers) }}
                    @endif
                    @if(method_exists($component, 'missingDescriptionRequirements') && $component->missingDescriptionRequirements() !== [])
                        <span class="process-requirement-print-star">*</span>
                    @endif
                </div>
                <div class="col-1 border-l-b details-row text-center" style="min-height: 32px; height: auto">{{ max(1, (int) $component->tdr->qty) }}</div>
                <div class="col-1 border-l-b details-row text-center" style="min-height: 32px; height: auto"></div>
                <div class="col-1 border-l-b-r details-row text-center" style="min-height: 32px; height: auto"></div>
            </div>
            @php $rowIndex++; @endphp
        @endforeach
    @elseif(isset($table_data) && count($table_data) > 0)
        @foreach($table_data as $data)
            @php
                $comp = $data['component'] ?? null;
                $processNumbers = isset($data['combined_ndt_number']) && $data['combined_ndt_number'] !== '' ? $data['combined_ndt_number'] : '';
                if ($processNumbers === '' && isset($data['process_name']) && $data['process_name']) {
                    $pn = $data['process_name'];
                    $pnModel = $pn instanceof \App\Models\ProcessName ? $pn : \App\Models\ProcessName::find(data_get($pn, 'id'));
                    $pnName = $pnModel?->identityName();
                    if ($pnName !== null) {
                        if (strpos($pnName, 'NDT-') === 0) {
                            $processNumbers = substr($pnName, 4);
                        } elseif ($pnName === 'Eddy Current Test') {
                            $processNumbers = '6';
                        } elseif ($pnName === 'BNI') {
                            $processNumbers = '5';
                        } else {
                            $processNumbers = substr($pnName, -1);
                        }
                    }
                }
                $serial = isset($data['extra_process']) ? ($data['extra_process']->serial_num ?? null) : null;
                $qty = isset($data['extra_process']) ? ($data['extra_process']->qty ?? 1) : ($data['qty'] ?? 1);
                $rowProcessName = $data['process_name'] ?? $process_name ?? null;
                $rowIdentity = $rowProcessName instanceof \App\Models\ProcessName ? $rowProcessName->identityName() : data_get($rowProcessName, 'name');
                $isUsMeasurement = \App\Models\ProcessName::normalizedNameKey($rowIdentity) === 'usmeasurement';
                if ($isUsMeasurement) {
                    $processNumbers = data_get($data['process'] ?? null, 'process', '');
                }
            @endphp
            @if($comp)
            <div class="row fs-8 data-row-ndt {{ $isUsMeasurement ? 'data-row-us-measurement' : '' }} {{ !empty($data['ndt_specification_text']) ? 'data-row-ndt-specification' : '' }}" data-row-index="{{ $rowIndex }}">
                <div class="col-1 border-l-b details-row text-center" style="height: 32px">{{ $comp->ipl_num }}</div>
                <div class="col-3 border-l-b details-row text-center" style="height: 32px; line-height: 1">
                    {{ $comp->part_number }}
                    @if($serial)<br>SN {{ $serial }}@endif
                </div>
                <div class="col-3 border-l-b details-row text-center" style="height: 32px">{{ $comp->name }}</div>
                <div class="col-2 border-l-b details-row text-center" style="{{ $isUsMeasurement || !empty($data['ndt_specification_text']) ? 'min-height: 32px; height: auto; white-space: pre-line; overflow-wrap: anywhere; flex-direction: column' : 'height: 32px' }}">{{ $processNumbers }}@if(!empty($data['ndt_specification_text']))<span class="process-description">{{ $data['ndt_specification_text'] }}</span>@endif</div>
                <div class="col-1 border-l-b details-row text-center" style="height: 32px">{{ $qty }}</div>
                <div class="col-1 border-l-b details-row text-center" style="height: 32px"></div>
                <div class="col-1 border-l-b-r details-row text-center" style="height: 32px"></div>
            </div>
            @php $rowIndex++; @endphp
            @endif
        @endforeach
    @endif

    @for ($i = 0; $i < $emptyRows; $i++)
        <div class="row fs-85 data-row-ndt empty-row" data-row-index="{{ $rowIndex }}">
            <div class="col-1 border-l-b details-row text-center" style="height: 32px"></div>
            <div class="col-3 border-l-b details-row text-center" style="height: 32px"></div>
            <div class="col-3 border-l-b details-row text-center" style="height: 32px"></div>
            <div class="col-2 border-l-b details-row text-center" style="height: 32px"></div>
            <div class="col-1 border-l-b details-row text-center" style="height: 32px"></div>
            <div class="col-1 border-l-b details-row text-center" style="height: 32px"></div>
            <div class="col-1 border-l-b-r details-row text-center" style="height: 32px"></div>
        </div>
        @php $rowIndex++; @endphp
    @endfor
</div>
