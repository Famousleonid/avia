@foreach($entries as $entry)
    @include('admin.ec.register.sheet-row', ['format' => $sampleClasses[$entry->id] ?? []])
@endforeach
