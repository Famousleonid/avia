<table data-ec-revisions-content data-count="{{ $revisions->count() }}"
       data-waiting="{{ $revisions->contains(fn ($revision) => $revision->sent_on && !$revision->received_on) ? '1' : '0' }}">
    <tbody>
        @foreach($revisions as $revision)
            @include('admin.ec.register.revision-row', ['revision' => $revision, 'number' => $revision->number])
        @endforeach
        @if($entry->canAddRevision())
            @include('admin.ec.register.revision-row', ['revision' => null, 'number' => $nextNumber])
        @elseif($revisions->isEmpty())
            <tr class="ec-revision-row"><td colspan="14" class="text-start ps-2">{{ $entry->orderNewEvent ? 'Repair closed · Order New' : 'Link this concession to the exact EC process to add a revision.' }}</td></tr>
        @endif
    </tbody>
</table>
