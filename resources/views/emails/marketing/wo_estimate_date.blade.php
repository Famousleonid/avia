{{-- The mailable escapes template text and variable values before handing blocks to the view. --}}
@foreach($bodyBlocks as $block)
    @if($block['type'] === 'table')
        @include('emails.marketing.partials.wo_estimate_details', ['rows' => $block['lines']])
    @else
        <p>{!! implode('<br>', $block['lines']) !!}</p>
    @endif
@endforeach
