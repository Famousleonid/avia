<ol class="ec-history">
    @foreach($events as $event)
        <li>
            <details>
                <summary>
                    <span class="ec-history-line">
                        <strong title="{{ $event->action }}">{{ $event->action }}</strong>
                        <span aria-hidden="true">·</span>
                        <span class="ec-history-actor" title="{{ $event->actor }}">{{ $event->actor }}</span>
                        <span aria-hidden="true">·</span>
                        <time datetime="{{ $event->created_at->toIso8601String() }}">{{ format_project_date($event->created_at) }} {{ $event->created_at->format('H:i') }}</time>
                    </span>
                </summary>
                @php
                    $details = $event->details['after'] ?? $event->details;
                    $before = $event->details['before'] ?? [];
                @endphp
                <dl>
                    @foreach(\Illuminate\Support\Arr::except($details, ['sample_key', 'draft_token', 'workorder_id', 'tdr_process_id', 'updated_at', 'created_at', 'id']) as $field => $value)
                        @php
                            $previous = array_key_exists($field, $before)
                                ? $formatActivityValue($before[$field]).' → '
                                : '';
                        @endphp
                        <dt>{{ Str::of($field)->replace('_', ' ')->ucfirst() }}</dt>
                        <dd>{{ $previous }}{{ $formatActivityValue($value) }}</dd>
                    @endforeach
                </dl>
            </details>
        </li>
    @endforeach
</ol>
