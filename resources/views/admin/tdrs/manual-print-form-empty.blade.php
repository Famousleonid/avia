@extends('admin.master')

@section('content')
    <div class="card m-2">
        <div class="card-header d-flex align-items-center flex-wrap gap-3">
            <h5 class="mb-0">{{ $title }} — WO {{ $workorder->number }}</h5>
            <span class="ms-auto">@include('shared.manual-reference', ['referenceManual' => $manual])</span>
        </div>
        <div class="card-body">
            <p>{{ $title }} print form is not available for this manual yet.</p>
            <a class="btn btn-outline-info" href="{{ route('tdrs.show', $workorder->id) }}">Back to TDR</a>
        </div>
    </div>
@endsection
