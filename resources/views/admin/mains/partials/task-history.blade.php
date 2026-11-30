@if($groups->isEmpty())
    <div class="text-muted small p-2">No saved dates for archived tasks.</div>
@else
    <div class="table-responsive">
        <table class="table table-sm table-bordered dir-table align-middle mb-0 main-archived-tasks-table">
            <thead>
                <tr><th scope="col">Task</th><th scope="col">Start</th><th scope="col">Finish</th></tr>
            </thead>
            @foreach($groups as $history)
                @php($first = $history->first())
                <tbody>
                    <tr class="main-archived-tasks-group">
                        <th scope="rowgroup" colspan="3">{{ $first->generalTaskRelation?->name ?? $first->task->generalTask?->name ?? 'Ungrouped' }}</th>
                    </tr>
                    @foreach($history as $row)
                        <tr data-history-task-id="{{ $row->task_id }}">
                            <th scope="row">{{ $row->task->name }}</th>
                            <td class="text-nowrap">{{ format_project_date($row->date_start) ?? '—' }}</td>
                            <td class="text-nowrap">{{ format_project_date($row->date_finish) ?? '—' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            @endforeach
        </table>
    </div>
@endif
