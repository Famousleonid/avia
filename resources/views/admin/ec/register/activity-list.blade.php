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
                    @if($event->action === \App\Services\EcOemCorrection::EVENT)
                        @php
                            $review = $event->details['review'];
                        @endphp
                        <dt>Decision</dt>
                        <dd>{{ $review['reference'] }} · {{ $review['part'] }} · Denied by OEM → {{ $review['result'] }}</dd>
                        <dt>Correction reason</dt><dd>{{ $review['reason'] }}</dd>
                        <dt>Supporting PDF</dt><dd>{{ $review['document'] }} (#{{ $event->details['media_id'] }})</dd>
                        <dt>Effect at confirmation</dt><dd>{{ $review['effect'] }}</dd>
                    @endif
                    @if($event->action === 'Legacy decision reviewed')
                        <dt>Review outcome</dt>
                        <dd>{{ $event->details['previous'] }} → {{ $event->details['label'] }}</dd>
                        <dt>Document reference or review note</dt>
                        <dd>{{ $event->details['reference'] }}</dd>
                    @endif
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
