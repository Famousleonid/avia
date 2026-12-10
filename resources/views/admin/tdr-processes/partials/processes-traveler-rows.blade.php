@foreach($travelerMembers as $member)
    @php
        $memberLocked = auth()->user()?->roleIs(['Technician', 'Team Leader']) && $member->hasAssignedExternalRo();
        $memberSpecs = \App\Models\TdrProcess::normalizeStoredProcessIds($member->processes);
    @endphp
    <tr data-id="{{ $member->id }}" data-fig-traveler-group="{{ $travelerGroup }}" class="traveler-block-row">
        <td class="text-center">{{ $member->processName?->name ?? 'N/A' }}</td>
        <td>
            @forelse($memberSpecs as $spec)
                <div>{{ $proces->firstWhere('id', $spec)?->process }}</div>
            @empty
                —
            @endforelse
        </td>
        <td class="process-description-cell">
            @if(\App\Models\ProcessName::isMachiningPrintedForm($member->processName) && count($memberSpecs))
                @foreach($memberSpecs as $spec)<div>{{ $member->descriptionForSpecification($spec) }}</div>@endforeach
            @else
                {{ $member->description }}
            @endif
        </td>
        <td>{{ $member->notes }}</td>
        <td data-process-no-drag class="text-center">
            @if($memberLocked)
                <button type="button" class="btn btn-outline-primary btn-sm" disabled title="{{ __('Assigned RO: only Admin or Manager can edit this process.') }}"><i class="bi bi-lock-fill"></i></button>
            @else
                <a class="btn btn-outline-primary btn-sm" href="{{ route('tdr-processes.edit', $member->id) }}" title="{{ __('Process Edit') }}"><i class="bi bi-pencil-square"></i></a>
            @endif
        </td>
        <td data-process-no-drag class="text-center">
            @if($loop->first)
                <i class="bi bi-check-circle-fill text-success" title="{{ __('Traveler created') }}" aria-label="{{ __('Traveler created') }}" role="img"></i>
                @include('admin.tdr-processes.partials.processes-body-traveler-form-controls', ['tdrProcessRow' => $member, 'standaloneTravelerForm' => true])
            @endif
        </td>
    </tr>
@endforeach
