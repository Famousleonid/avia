@extends('admin.master')

@section('content')
    <main class="container py-4">
        <h2>Preview STD Review for WO {{ $workorder->number }}</h2>
        @error('std_workflow_version')
            <div class="alert alert-warning" role="alert">{{ $message }}</div>
        @enderror
        @include('admin.tdrs.partials.std-workflow-summary')
        <form method="POST" class="mt-4" action="{{ route('workorders.std-workflow.apply', $workorder) }}">
            @csrf
            @method('PATCH')
            <a class="btn btn-outline-secondary" href="{{ route('tdrs.show', $workorder->id) }}">Keep current workflow</a>
            @unless($existingHistory)
                <button class="btn btn-primary" type="submit">Apply STD Review to this WO</button>
            @endunless
        </form>
    </main>
@endsection
