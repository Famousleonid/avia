<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Disposition Report W{{ $workorder->number }}</title>
    <style>
        @page { margin: {{ $plannedPages === null ? '60pt 34pt 45pt' : '0' }}; }
        body { color: #000; font: 11pt/1.25 Times, 'DejaVu Serif', serif; margin: 0; }
        h1 { margin: 0 0 9pt; text-align: center; font-size: 17pt; line-height: 1.2; word-wrap: break-word; }
        h1 small { font-size: inherit; }
        h2 { margin: 12pt 0 4pt; font-size: 11pt; page-break-after: avoid; }
        p { margin: 0 0 6pt; }
        .text { white-space: pre-wrap; overflow-wrap: break-word; }
        .photo-caption { margin: 6pt 0 4pt; page-break-after: avoid; }
        .photo-strip { page-break-inside: avoid; }
        .photo-end { margin-bottom: 8pt; }
        .signature { width: 100%; margin-top: 30pt; page-break-inside: avoid; table-layout: fixed; }
        .signature td { padding: 3pt; vertical-align: bottom; }
        .signature span { display: block; border-top: 1pt solid #111; width: 85%; padding-top: 3pt; text-align: center; min-height: 12pt; }
        .planned-sheet { position: relative; height: 791pt; }
        .planned-sheet + .planned-sheet { page-break-before: always; }
        .planned-block { position: absolute; left: 34pt; width: 544pt; margin: 0; }
    </style>
</head>
<body>
@if($plannedPages !== null)
@foreach($plannedPages as $blocksOnPage)
    <div class="planned-sheet">
    @foreach($blocksOnPage as $block)
        @switch($block['kind'])
            @case('header')
                <h1 class="planned-block" style="top:{{ $block['y'] + 34 }}pt">{{ $draft['component'] ? 'Disposition of the '.$draft['component'] : 'Disposition Report' }}
                @if($draft['part_number'] || $draft['serial_number'])
                    <br><small>{{ implode(', ', array_filter([$draft['part_number'] ? 'P/N '.$draft['part_number'] : '', $draft['serial_number'] ? 'S/N '.$draft['serial_number'] : ''])) }}</small>
                @endif
                </h1>
                @break
            @case('heading')
                <h2 class="planned-block" style="top:{{ $block['y'] }}pt">{{ $block['text'] }}</h2>
                @break
            @case('signature')
                <div class="planned-block" style="top:{{ $block['y'] }}pt">
                    <table class="signature" style="margin-top:0"><tr>
                        <td><strong>Director of Maintenance</strong></td>
                        <td><span>{{ $draft['signer'] }}</span></td>
                        <td><strong>Date</strong> {{ $draft['report_date'] ? format_project_date($draft['report_date']) : '_____________' }}</td>
                    </tr></table>
                </div>
                @break
            @case('photos')
                <div class="planned-block" data-report-block="{{ $block['key'] }}" data-photo-offset="{{ $block['offset'] }}"
                     style="top:{{ $block['y'] }}pt;height:{{ $block['height'] }}pt"></div>
                @break
            @default
                <div class="planned-block text" style="top:{{ $block['y'] + 2 }}pt">{{ $block['text'] }}</div>
        @endswitch
    @endforeach
    </div>
@endforeach
@else
@php
    $printText = static fn (string $text): string => $text === '' || preg_match('/\R$/uD', $text) ? $text."\u{00A0}" : $text;
@endphp
<h1 data-report-block="header">{{ $draft['component'] ? 'Disposition of the '.$draft['component'] : 'Disposition Report' }}
    @if($draft['part_number'] || $draft['serial_number'])
        <br><small>{{ implode(', ', array_filter([$draft['part_number'] ? 'P/N '.$draft['part_number'] : '', $draft['serial_number'] ? 'S/N '.$draft['serial_number'] : ''])) }}</small>
    @endif
</h1>
@foreach($sections as $label => $section)
    @php
        $sectionKey = $sectionKeys[$loop->index];
    @endphp
    <h2 data-report-block="{{ $sectionKey }}-heading">{{ $loop->iteration }}. {{ $label }}</h2>
    @if($section['text'] !== '' || isset($section['text_height']))
        <p class="text" data-report-block="{{ $sectionKey }}-notes" data-report-text @isset($section['text_height']) style="min-height:{{ $section['text_height'] * .75 }}pt" @endisset>{{ $printText($section['text']) }}</p>
    @endif
    @foreach($section['findings'] as $finding)
        @php
            $numbers = array_column($finding['photos'], 'number');
            $resized = isset($finding['text_height']);
            $findingKey = $sectionKey.'-finding-'.$loop->index;
        @endphp
        @if($resized)
            <p class="text" data-report-block="{{ $findingKey }}-text" data-report-text style="min-height:{{ $finding['text_height'] * .75 }}pt">{{ $printText($finding['text']) }}</p>
        @endif
        @if($numbers)
            @php
                $lines = preg_split('/\R/u', $resized ? '' : $finding['text']);
                $caption = array_pop($lines);
            @endphp
            @if(count($lines))
                <div class="text" data-report-block="{{ $findingKey }}-text" data-report-text>{{ implode("\n", $lines) }}&#160;</div>
            @endif
            <div class="photo-caption text" data-report-block="{{ $findingKey }}-caption"><span data-report-block="{{ $findingKey }}-last-line" data-report-text>{{ $caption }}</span>{{ $caption !== '' ? ' ' : '' }}Pic. #{{ implode(' and ', $numbers) }}.</div>
            @php
                $photoHeight = max(array_column($finding['photos'], 'height'));
                $strips = (int) ceil($photoHeight / 12);
                $stripHeight = $photoHeight / $strips;
            @endphp
            @for($strip = 0; $strip < $strips; $strip++)
                <div class="photo-strip{{ $strip === $strips - 1 ? ' photo-end' : '' }}"
                     data-report-block="{{ $findingKey }}-photos" data-photo-offset="{{ $strip * $stripHeight }}"
                     style="height:{{ $stripHeight }}pt"></div>
            @endfor
        @elseif(!$resized && $finding['text'] !== '')
            <p class="text" data-report-block="{{ $findingKey }}-text" data-report-text>{{ $printText($finding['text']) }}</p>
        @endif
    @endforeach
@endforeach
<table class="signature" data-report-block="signature"><tr>
    <td><strong>Director of Maintenance</strong></td>
    <td><span>{{ $draft['signer'] }}</span></td>
    <td><strong>Date</strong> {{ $draft['report_date'] ? format_project_date($draft['report_date']) : '_____________' }}</td>
</tr></table>
@endif
</body>
</html>
