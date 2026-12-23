<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Log Card</title>
    <link rel="stylesheet" href="{{asset('assets/Bootstrap 5/bootstrap.min.css')}}">

    <style>
        :root {
            --log-card-description-font-size: 14px;
            --log-card-table-font-size: 14px;
            --log-card-grid-columns: repeat(2, minmax(0, 1.15fr)) repeat(2, minmax(0, 1fr)) repeat(6, minmax(0, 0.95fr)) repeat(2, minmax(0, 1fr));
        }

        body {
            margin: 0;
            padding: 0;
            font-family: "Times New Roman", serif;
            font-size: 0.85rem; /* Уменьшаем базовый размер шрифта на 15% */
        }

        .container-fluid {
            max-width: 980px;
            max-height: calc(100vh - 40px); /* Увеличиваем отступ от футера */
            /*height: auto;*/
            /*transform: scale(0.8);*/
            transform-origin: top left;
            padding: 3px;
            margin-left: 0;
            margin-right: auto;

        }


        @media print {
            /* Задаем размер страницы Letter (8.5 x 11 дюймов) */
            @page {
                /*size: letter landscape;*/
                size: 11in 8.5in;
                margin: 6mm;
            }

            /* Убедитесь, что вся страница помещается на один лист */
            html, body {
                height: auto;
                width: auto;
                margin-left: 3px;
                padding: 0;
            }

            .container-fluid {
                max-height: none !important;
                overflow: visible !important;
            }

            /* Отключаем разрывы страниц внутри элементов */
            table, h1, p {
                page-break-inside: avoid;
            }

            /* Скрываем ненужные элементы при печати */
            .no-print {
                display: none;
            }

            /* Колонтитул внизу страницы */
            footer {
                position: fixed;
                bottom: 0;
                left: 0;
                right: 0;
                width: 100%;
                text-align: center;
                font-size: 12px;
                background-color: #fff;
                padding: 2px 0;
                margin: 0;
            }

            /* Уменьшаем отступы в таблицах */
            .div13, .div14, .div15, .div16, .div17, .div18, .div19, .div20, .div21, .div22 {
                padding-top: 1px !important;
                padding-bottom: 1px !important;
            }
            /* Обрезка контента и размещение на одной странице */
            .container {
                max-height: 100vh;
                overflow: hidden;
            }
            .border-r {
                -webkit-print-color-adjust: exact;
                print-color-adjust: exact;
            }
        }

        .border-all {
            border: 1px solid black;
        }
        .border-all-b {
            border: 2px solid black;
        }

        .border-l-t-r {
            border-left: 1px solid black;
            border-top: 1px solid black;
            border-right: 1px solid black;
        }
        .border-l-b-r {
            border-left: 1px solid black;
            border-bottom: 1px solid black;
            border-right: 1px solid black;
        }
        .border-lll-b-r {
            border-left: 8px  solid lightgrey;
            border-bottom: 1px solid black;
            border-right: 1px solid black;
        }
        .border-b-r {
            border-bottom: 1px solid black;
            border-right: 1px solid black;
        }
        .border-r {
            border-right: 1px solid black;
        }
        .border-l-b-rrr {
            border-left: 1px solid black;
            border-bottom: 1px solid black;
            border-right: 5px solid black;
        }
        .border-l-b {
            border-left: 1px solid black;
            border-bottom: 1px solid black;

        }
        .border-t-r {
            border-top: 1px solid black;
            border-right: 1px solid black;
        }
        .border-t-b {
            border-top: 1px solid black;
            border-bottom: 1px solid black;
        }
        .border-l-t-b {
            border-left: 1px solid black;
            border-top: 1px solid black;
            border-bottom: 1px solid black;
        }
        .border-l-t {
            border-left: 1px solid black;
            border-top: 1px solid black;
        }
        .border-l {
            border-left: 1px solid black;
        }
        .border-ll-bb {
            border-left: 2px solid black;
            border-bottom: 2px solid black;

        }
        .border-ll-bb-rr {
            border-left: 2px solid black;
            border-bottom: 2px solid black;
            border-right: 2px solid black;
        }
        .border-bb {
            border-bottom: 2px solid black;
        }
        .border-b {
            border-bottom: 1px solid black;
        }
        .border-t-r-b {
            border-top: 1px solid black;
            border-right: 1px solid black;
            border-bottom: 1px solid black;
        }
        .border-t {
            border-top: 1px solid black;

        }
        .border-tt-gr {
            border-top: 3px solid gray;

        }
        .border-r-b {

            border-right: 1px solid black;
            border-bottom: 1px solid black;
        }
        .text-center {
            text-align: center;

        }

        .text-black {
            color: #000;
        }

        /*.p-1, .p-2, .p-3, .p-4 {*/
        /*    padding: 0.25rem;*/
        /*    padding: 0.5rem;*/
        /*    padding: 0.75rem;*/
        /*    padding: 1rem;*/
        /*}*/

        .topic-header {
            width: 100px;
        }

        .topic-content {
            width: 600px;
        }

        .topic-content-2 {
            width: 701px;
        }

        .hrs-topic, .trainer-init {
            width: 100px;
        }
        .hrs-topic-1,.trainer-init-1 {
            width: 98px;
        }
        .trainer-init-1 {
            width: 99px;
        }
        .fs-9 {
            font-size: 0.77rem; /* уменьшено с 0.9rem на 15% */
        }
        .fs-8 {
            font-size: 0.68rem; /* уменьшено с 0.8rem на 15% */
        }
        .fs-7 {
            font-size: 0.595rem; /* уменьшено с 0.7rem на 15% */
        }
        .fs-75 {
            font-size: 0.64rem; /* уменьшено с 0.75rem на 15% */
        }
        .fs-4 {
            font-size: 0.34rem; /* уменьшено с 0.4rem на 15% */
        }

        .details-row {
            display: flex;
            align-items: center; /* Выравнивание элементов по вертикали */
            height: 36px; /* Фиксированная высота строки */
        }
        .details-cell {
            flex-grow: 1; /* Позволяет колонкам растягиваться и занимать доступное пространство */
            display: flex;
            justify-content: center; /* Центрирование содержимого по горизонтали */
            align-items: center; /* Центрирование содержимого по вертикали */
            border: 1px solid black; /* Границы для наглядности */
        }
        .check-icon {
            width: 24px; /* Меньший размер изображения */
            height: auto;
            margin: 0 5px; /* Отступы вокруг изображения */
        }
        .page-break {
            page-break-after: always;
        }


        .parent {
            display: grid;
            grid-template-columns: var(--log-card-grid-columns);
            grid-auto-rows: minmax(27px, auto);
            gap: 0px;
        }

        .log-card-table,
        .log-card-table > div,
        .log-card-table .log-card-record-row > div {
            font-size: var(--log-card-table-font-size, 14px) !important;
            line-height: 1.12;
        }

        .log-card-table .log-card-data-row > .div13 {
            font-size: var(--log-card-description-font-size, 14px) !important;
        }

        .log-card-record-row {
            display: grid;
            grid-column: 1 / -1;
            grid-template-columns: var(--log-card-grid-columns);
            break-inside: avoid;
            page-break-inside: avoid;
        }

        .log-card-data-row {
            --log-card-data-row-height: 27px;
            min-height: var(--log-card-data-row-height);
        }

        .log-card-data-row > div {
            min-height: var(--log-card-data-row-height) !important;
        }

        .log-card-data-row--dual-part-number {
            --log-card-data-row-height: 39px;
        }

        .log-card-print-page {
            position: relative;
            display: block;
            height: 7.55in;
            min-height: 0;
            padding-bottom: 0.34in;
            box-sizing: border-box;
            overflow: hidden;
            break-after: page;
            page-break-after: always;
        }

        .log-card-print-page:last-of-type {
            break-after: auto;
            page-break-after: auto;
        }

        .log-card-page-body {
            height: 100%;
            overflow: visible;
        }

        .log-card-page-footer {
            display: grid;
            grid-template-columns: 1fr auto 1fr;
            align-items: center;
            width: 100%;
            position: absolute;
            left: 0;
            right: 0;
            bottom: 0;
            padding: 5px 5px;
            font-size: 12px;
            background-color: #fff;
            box-sizing: border-box;
        }

        @media print {
            .log-card-record-row {
                break-inside: avoid-page;
                page-break-inside: avoid;
            }

            .log-card-continuation-section {
                break-before: page;
                page-break-before: always;
            }
        }

        .div1 {
            grid-column: span 2 / span 2;
            grid-row: span 2 / span 2;
        }

        .div2 {
            grid-column: span 4 / span 4;
            grid-column-start: 3;
        }

        .div3 {
            grid-column: span 4 / span 4;
            grid-column-start: 7;
        }

        .div4 {
            grid-column: span 2 / span 2;
            grid-row: span 2 / span 2;
            grid-column-start: 11;
        }

        .div5 {
            grid-column-start: 3;
            grid-row-start: 2;
        }

        .div6 {
            grid-column-start: 4;
            grid-row-start: 2;
        }

        .div7 {
            grid-column-start: 5;
            grid-row-start: 2;
        }

        .div8 {
            grid-column-start: 6;
            grid-row-start: 2;
        }

        .div9 {
            grid-column-start: 7;
            grid-row-start: 2;
        }

        .div10 {
            grid-column-start: 8;
            grid-row-start: 2;
        }

        .div11 {
            grid-column-start: 9;
            grid-row-start: 2;
        }

        .div12 {
            grid-column-start: 10;
            grid-row-start: 2;
        }
        /*.div13 {*/
        /*    grid-column: span 2 / span 2;*/
        /*}*/

        /*.div14 {*/
        /*    grid-column-start: 3;*/
        /*}*/

        /*.div15 {*/
        /*    grid-column-start: 4;*/
        /*}*/
        .div13 {
            grid-column-start: 1;
            grid-column: span 2 / span 2;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
            height: 27px; /* Фиксированная высота */
            display: flex;
            align-items: center;
            justify-content: center;
        }

        .div14 {
            grid-column-start: 3;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
            height: 27px; /* Фиксированная высота */
            display: flex;
            align-items: center;
            justify-content: center;
        }

        .div15 {
            grid-column-start: 4;
            /*white-space: nowrap;*/
            /*overflow: hidden;*/
            /*text-overflow: ellipsis;*/
            height: 27px; /* Фиксированная высота */
            display: flex;
            align-items: center;
            justify-content: center;
            word-wrap: break-word;
            word-break: break-word;
            line-height: 1.1;
        }
        .div16 {
            grid-column-start: 5;
        }

        .div17 {
            grid-column-start: 6;
        }
        .div60 {
            grid-column-start: 6;
            grid-column: span 5 / span 5;
        }
        .div18 {
            grid-column-start: 7;
        }

        .div19 {
            grid-column-start: 8;
        }

        .div20 {
            grid-column-start: 9;
        }

        .div21 {
            grid-column-start: 10;
        }

        .div22 {
            grid-column: span 2 / span 2;
            grid-column-start: 11;
        }
        .div31 {
            grid-column: span 2 / span 2;
            grid-row: span 2 / span 2;
        }

        .div32 {
            grid-row: span 2 / span 2;
            grid-column-start: 3;
        }

        .div33 {
            grid-row: span 2 / span 2;
            grid-column-start: 4;
        }

        .div34 {
            grid-column: span 3 / span 3;
            grid-column-start: 5;
        }

        .div35 {
            grid-column: span 3 / span 3;
            grid-column-start: 8;
        }

        .div36 {
            grid-column: span 2 / span 2;
            grid-row: span 2 / span 2;
            grid-column-start: 11;
        }

        .div37 {
            grid-column-start: 5;
            grid-row-start: 2;
        }

        .div38 {
            grid-column-start: 6;
            grid-row-start: 2;
        }

        .div39 {
            grid-column-start: 7;
            grid-row-start: 2;
        }

        .div40 {
            grid-column-start: 8;
            grid-row-start: 2;
        }

        .div41 {
            grid-column-start: 9;
            grid-row-start: 2;
        }

        .div42 {
            grid-column-start: 10;
            grid-row-start: 2;
        }
        .div51 {
            grid-column: span 2 / span 2;
        }

        .div52 {
            grid-column: span 9 / span 9;
            grid-column-start: 3;
        }

        .div53 {
            /*grid-column: span 2 / span 2;*/
            grid-column-start: 11;
        }

    </style>
</head>

<body>
@include('shared.print-mark.qr', ['printMarkFormKey' => 'log_card'])

<!-- Кнопка для печати -->
@include('admin.log_card.partials.print-settings')
<div class="container-fluid">
    <section class="log-card-print-page">
        <div class="log-card-page-body">
    <div class="row " style="height: 80px">
        <div class="col-4">
            <div>
                <img src="{{ asset('img/icons/AT_logo-rb.svg') }}" alt="Logo"
                     style="width: 140px; margin: 0px 3px 0;">
            </div>


            <div class="d-flex fs-75 mt-2">
                <h7>UNIT:</h7>
                <div class="ms-1">
                    @foreach($manuals as $manual)
                        @if($manual->id == $current_wo->unit->manual_id)
                            <h7 class=""> {{$manual->title}}</h7>
                        @endif
                    @endforeach
                </div>
            </div>
            <div class="d-flex fs-75">
                <h7>AUTHORIZED OVERHAUL LIFE:</h7>
                <div class="ms-1">
                    @foreach($manuals as $manual)
                        @if($manual->id == $current_wo->unit->manual_id)
                            <h7 class=""> {{$manual->ovh_life}}</h7>
                        @endif
                    @endforeach
                </div>
            </div>

        </div>
        <div class="col-4">
            <h5 class="pt-1  text-black "><strong>LANDING GEAR LOG CARD </strong></h5>

            <div class="row">
                <div class="d-flex fs-75 mt-2">
                    <div class="col-3 "><h7>PART NO:</h7></div>
                    <div class="col"><h7 class="2 "> {{$current_wo->unit->part_number}}</h7></div>
                </div>
            </div>
            <div class="row">
                <div class="d-flex fs-75">
                    <div class="col-3 "><h7>SERIAL NO:</h7></div>
                    <div class="col"> <h7 class=" "> {{$current_wo->serial_number}}</h7></div>
                </div>
            </div>

        </div>

        <div class="col-4">
            <!-- Log Image -->
            @foreach($manuals as $manual)
                @if($manual->id == $current_wo->unit->manual_id && $manual->hasMedia('manuals_log'))
                    <div class=" " style="height: 70px; width: 160px;margin-left: 100px">
                        <img class="" src="{{ $manual->getFirstMediaThumbnailUrl('manuals_log') }}"
                             width="160" height="70" alt="Image Log"/>
                    </div>
                @endif
            @endforeach

        </div>
    </div>


    <div class="border-l-t-r">
        <div class="text-center pt-2 fs-75" style="height: 28px">
            <strong>AIRCRAFT INSTALLATION RECORDS</strong>
        </div>
    </div>

    <div class="parent log-card-table">
        <div class="div1 text-center fs-7 border-all pt-3">Aircraft Reg./Con.No.</div>
        <div class="div2 text-center fs-7 border-t-r  pt-1">FITTED TO AIRCRAFT</div>
        <div class="div3 text-center fs-7 border-t-r-b  pt-1">REMOVED FROM AIRCRAFT</div>
        <div class="div4 text-center fs-7 border-t-r-b pt-3">REASON FOR REMOVAL</div>
        <div class="div5 text-center fs-7 border-t-r-b pt-1">DATE</div>
        <div class="div6 text-center fs-7 border-t-r-b pt-1">C.S.O.</div>
        <div class="div7 text-center fs-7 border-t-r-b pt-1">C.S.N.</div>
        <div class="div8 text-center fs-7 border-t-r-b pt-1">A/F CYCLES</div>
        <div class="div9 text-center fs-7 border-r-b pt-1">DATE</div>
        <div class="div10 text-center fs-7 border-r-b pt-1">C.S.O.</div>
        <div class="div11 text-center fs-7 border-r-b pt-1">C.S.N.</div>
        <div class="div12 text-center fs-7 border-r-b pt-1">A/F CYCLES</div>

        @for($i=0; $i<6; $i++)
            <div class="div13 border-l-b-r" style="height: 27px"> </div>
            <div class="div14 border-b-r" > </div>
            <div class="div15 border-b-r" > </div>
            <div class="div16 border-b-r" > </div>
            <div class="div17 border-b-r" > </div>
            <div class="div18 border-b-r" > </div>
            <div class="div19 border-b-r" > </div>
            <div class="div20 border-b-r" > </div>
            <div class="div21 border-b-r" > </div>
            <div class="div22 border-b-r" > </div>
        @endfor
    </div>
    <div class="border-l-t-r mt-1 ">
        <div class="row">
            <div class="col-10 pt-1  fs-75 " style="text-align: center; padding-left: 28ch;">
                <strong>PRIMARY MEMBER RECORDS</strong>
            </div>
            <div class="col-2 text-center"><strong>W{{$current_wo->number}}</strong></div>
        </div>
    </div>


    <div class="parent log-card-table">
        <div class="div31 text-center fs-8 border-all pt-3">DESCRIPTION</div>
        <div class="div32 text-center fs-8 border-t-r-b pt-3">PART NO.</div>
        <div class="div33 text-center fs-8 border-t-r-b pt-3">SERIAL NO.</div>
        <div class="div34 text-center fs-8 border-t-r-b pt-1">FITTER TO GEAR</div>
        <div class="div35 text-center fs-8 border-t-r-b pt-1">REMOVED FROM GEAR</div>
        <div class="div36 text-center fs-8 border-t-r-b pt-3">REASON FOR REMOVAL</div>
        <div class="div37 text-center fs-8 border-r-b pt-1">DATE.</div>
        <div class="div38 text-center fs-8 border-r-b pt-1">C.S.O.</div>
        <div class="div39 text-center fs-8 border-r-b pt-1">C.S.N</div>
        <div class="div40 text-center fs-8 border-r-b pt-1">DATE</div>
        <div class="div41 text-center fs-8 border-r-b pt-1">C.S.O.</div>
        <div class="div42 text-center fs-8 border-r-b pt-1">C.S.N.</div>

        @foreach($componentData_1 as $item)
            @php
                if (($item['row_type'] ?? '') === 'manual') {
                    $manualForRow = !empty($item['manual_id'] ?? null) ? $manuals->firstWhere('id', (int) $item['manual_id']) : null;
                    $manualLabel = trim((string) ($manualForRow->number ?? ($item['manual_number'] ?? '')));
                    if ($manualLabel === '') {
                        $manualLabel = trim(strtok((string) ($item['manual_label'] ?? ''), ' ') ?: '');
                    }
                } else {
                    $manualLabel = null;
                }
            @endphp
            @if(($item['row_type'] ?? '') === 'manual')
                @if(\App\Services\LogCardChildPositions::missing($item))
                    @php $manualLabel = \App\Services\LogCardChildPositions::label($item); @endphp
                @endif
                <div class="log-card-record-row">
                    <div class="border-l-b-r text-start align-content-center ps-2 pt-1 fs-7" style="grid-column: 1 / -1; min-height: 27px;">
                        {{ $manualLabel }}
                    </div>
                </div>
                @continue
            @endif
            @php
                $comp = $components->firstWhere('id', $item['component_id']);
                $hasSerialNumber = !empty($item['serial_number']);
                $hasAssySerialNumber = isset($item['assy_serial_number']) && !empty($item['assy_serial_number']);
                $assyPartNumber = trim((string) ($item['assy_part_number'] ?? ($comp->assy_part_number ?? '')));
                $hasAssyPartNumber = $assyPartNumber !== '';
                $displayName = $item['name'] ?? $item['description'] ?? ($comp->name ?? '');
                $displayName = \App\Services\LogCardChildPositions::description($item, $displayName);
                $displayPartNumber = $item['part_number'] ?? ($comp->part_number ?? '');
                $hasDualPartNumber = $hasAssyPartNumber && trim((string) $displayPartNumber) !== '';
            @endphp
            <div class="log-card-record-row log-card-data-row{{ $hasDualPartNumber ? ' log-card-data-row--dual-part-number' : '' }}">
            <div class="div13 border-l-b-r text-center pt-1 fs-7">
                {{ $displayName }}
{{--                --}}
{{--                {{ $comp ? $comp->name : '' }}--}}
{{--                @if($hasAssySerialNumber && !$hasSerialNumber)--}}
{{--                    , S/A--}}
{{--                @endif--}}
            </div>
            <div class="div14 border-b-r text-center pt-1 fs-7 " style="line-height: 1.2" >
                @if($hasAssyPartNumber && !$hasAssySerialNumber)
                    @if($displayPartNumber)
                        {{ $displayPartNumber }} <br>
                        ({{ $assyPartNumber }})
                    @else
                        {{ $assyPartNumber }}
                    @endif
                @elseif($hasAssySerialNumber && !$hasSerialNumber)
                    {{ $assyPartNumber }}
                @else
                    @if($hasAssySerialNumber && $hasSerialNumber)
                        {{ $displayPartNumber }} <br>
                        @if($assyPartNumber !== '')
                            ({{ $assyPartNumber }})
                        @endif
                    @else
                        {{ $displayPartNumber }}
                    @endif

                @endif

{{--                @if($hasAssySerialNumber && !$hasSerialNumber)--}}
{{--                    {{ $comp ? $comp->assy_part_number : '' }}--}}
{{--                @else--}}
{{--                    {{ $comp ? $comp->part_number : '' }}--}}
{{--                @endif--}}
            </div>
            <div class="div15 border-b-r  text-center pt-1 fs-7" style="line-height: 1.2">
{{--                {{ $item['serial_number'] }}--}}
{{--                @if($hasAssySerialNumber)--}}
{{--                    <br>--}}
{{--                    ({{ $item['assy_serial_number']}})--}}
{{--                @endif--}}

                @if($hasAssyPartNumber && !$hasAssySerialNumber)
                    {{ $item['serial_number'] ?? '' }}
                    @if(!empty($item['serial_number']))
                        <br>&nbsp;
                    @endif
                @elseif($hasAssySerialNumber && !$hasSerialNumber)
                    {{ $item['assy_serial_number'] }}
                @else
                    @if($hasAssySerialNumber && $hasSerialNumber)
                        {{ $item['serial_number']}} <br>
                        ({{ $item['assy_serial_number']}})
                    @else
                        {{ $item['serial_number'] }}
                    @endif

                @endif
            </div>
            <div class="div16 border-b-r" > </div>
{{--            @if($hasAssyPartNumber && $hasAssySerialNumber && $hasSerialNumber)--}}
{{--                <div class="div17 border-b-r text-center pt-1 fs-7" style="grid-column: span 5 / span 5;">--}}
{{--                    {{__(' ASSY PN ')}} {{$comp->assy_part_number}}{{__(' ASSY SN ')}} {{$item['assy_serial_number'] ?? ''}}--}}
{{--                </div>--}}
{{--                <div class="div22 border-b-r text-center pt-1 fs-75" >--}}
{{--                    @php--}}
{{--                        $reasonCode = $codes->firstWhere('id', $item['reason']);--}}
{{--                    @endphp--}}
{{--                    {{ $reasonCode ? $reasonCode->name : $item['reason'] }}--}}
{{--                </div>--}}
{{--            @else--}}
                <div class="div17 border-b-r" > </div>
                <div class="div18 border-b-r" > </div>
                <div class="div19 border-b-r" > </div>
                <div class="div20 border-b-r" > </div>
                <div class="div21 border-b-r" > </div>
                <div class="div22 border-b-r text-center pt-1 fs-75" >
                    @php
                        $reasonValue = $item['reason'] ?? '';
                        $reasonCode = $codes->firstWhere('id', $reasonValue);
                    @endphp
                    {{ $reasonCode ? $reasonCode->name : $reasonValue }}
                </div>
{{--            @endif--}}
            </div>
        @endforeach

        @for($i=0; $i<$firstPrintPageRows-$log_count_1; $i++)
            <div class="log-card-record-row">
            <div class="div13 border-l-b-r" style="height: 27px"></div>
            <div class="div14 border-b-r" > </div>
            <div class="div15 border-b-r" > </div>
            <div class="div16 border-b-r" > </div>
            <div class="div17 border-b-r" > </div>
            <div class="div18 border-b-r" > </div>
            <div class="div19 border-b-r" > </div>
            <div class="div20 border-b-r" > </div>
            <div class="div21 border-b-r" > </div>
            <div class="div22 border-b-r" > </div>
            </div>
        @endfor
        <div class="mb-2"></div>
    </div>
        </div>
        <footer class="log-card-page-footer">
            <div class="text-start">{{__("Form #008")}}</div>
            <div class="text-center">1 of {{$totalPrintPages}}</div>
            <div class="text-end pe-4">{{__('Rev#0, 15/Dec/2012   ')}}</div>
        </footer>
    </section>
    {{--    <div style="page-break-before: always;"></div>--}}
    @foreach($continuationPrintPages as $continuationPageIndex => $componentDataPage)
    <section class="log-card-print-page log-card-continuation-section">
        <div class="log-card-page-body">
    <div class="mt-3">
        <div class="border-l-t-r ">
            <div class="row">
                <div class="col-10 pt-1  fs-75 " style="text-align: center; padding-left: 28ch;">
                    <strong>PRIMARY MEMBER RECORDS</strong>
                </div>
                <div class="col-2 text-center"><strong>W{{$current_wo->number}}</strong></div>
            </div>
        </div>
        <div class="parent log-card-table">
            <div class="div31 text-center fs-8 border-all pt-3">DESCRIPTION</div>
            <div class="div32 text-center fs-8 border-t-r-b pt-3">PART NO.</div>
            <div class="div33 text-center fs-8 border-t-r-b pt-3">SERIAL NO.</div>
            <div class="div34 text-center fs-8 border-t-r-b pt-1">FITTER TO GEAR</div>
            <div class="div35 text-center fs-8 border-t-r-b pt-1">REMOVED FROM GEAR</div>
            <div class="div36 text-center fs-8 border-t-r-b pt-3">REASON FOR REMOVAL</div>
            <div class="div37 text-center fs-8 border-r-b pt-1">DATE.</div>
            <div class="div38 text-center fs-8 border-r-b pt-1">C.S.O.</div>
            <div class="div39 text-center fs-8 border-r-b pt-1">C.S.N</div>
            <div class="div40 text-center fs-8 border-r-b pt-1">DATE</div>
            <div class="div41 text-center fs-8 border-r-b pt-1">C.S.O.</div>
            <div class="div42 text-center fs-8 border-r-b pt-1">C.S.N.</div>

            @foreach($componentDataPage as $item)
                @php
                    if (($item['row_type'] ?? '') === 'manual') {
                        $manualForRow = !empty($item['manual_id'] ?? null) ? $manuals->firstWhere('id', (int) $item['manual_id']) : null;
                        $manualLabel = trim((string) ($manualForRow->number ?? ($item['manual_number'] ?? '')));
                        if ($manualLabel === '') {
                            $manualLabel = trim(strtok((string) ($item['manual_label'] ?? ''), ' ') ?: '');
                        }
                    } else {
                        $manualLabel = null;
                    }
                @endphp
                @if(($item['row_type'] ?? '') === 'manual')
                    @if(\App\Services\LogCardChildPositions::missing($item))
                        @php $manualLabel = \App\Services\LogCardChildPositions::label($item); @endphp
                    @endif
                    <div class="log-card-record-row">
                        <div class="border-l-b-r text-start align-content-center ps-2 pt-1 fs-7" style="grid-column: 1 / -1; min-height: 27px;">
                            {{ $manualLabel }}
                        </div>
                    </div>
                    @continue
                @endif
                @php
                    $comp = $components->firstWhere('id', $item['component_id']);
                    $hasSerialNumber = !empty($item['serial_number']);
                    $hasAssySerialNumber = isset($item['assy_serial_number']) && !empty($item['assy_serial_number']);
                    $assyPartNumber = trim((string) ($item['assy_part_number'] ?? ($comp->assy_part_number ?? '')));
                    $hasAssyPartNumber = $assyPartNumber !== '';
                    $displayName = $item['name'] ?? $item['description'] ?? ($comp->name ?? '');
                    $displayName = \App\Services\LogCardChildPositions::description($item, $displayName);
                    $displayPartNumber = $item['part_number'] ?? ($comp->part_number ?? '');
                    $hasDualPartNumber = $hasAssyPartNumber && trim((string) $displayPartNumber) !== '';
                @endphp
                <div class="log-card-record-row log-card-data-row{{ $hasDualPartNumber ? ' log-card-data-row--dual-part-number' : '' }}">
                <div class="div13 border-l-b-r text-center pt-1 fs-7">

                    {{ $displayName }}

{{--                    {{ $comp ? $comp->name : '' }}--}}
{{--                    @if($hasAssySerialNumber && !$hasSerialNumber)--}}
{{--                        , S/A--}}
{{--                    @endif--}}
                </div>
                <div class="div14 border-b-r text-center pt-1 fs-7" style="line-height: 1.2">
                    @if($hasAssyPartNumber && !$hasAssySerialNumber)
                        @if($displayPartNumber)
                            {{ $displayPartNumber }} <br>
                            ({{ $assyPartNumber }})
                        @else
                            {{ $assyPartNumber }}
                        @endif
                    @elseif($hasAssySerialNumber && !$hasSerialNumber)
                        {{ $assyPartNumber }}
                    @else
                        @if($hasAssySerialNumber && $hasSerialNumber)
                            {{ $displayPartNumber }} <br>
                            @if($assyPartNumber !== '')
                                ({{ $assyPartNumber }})
                            @endif
                        @else
                            {{ $displayPartNumber }}
                        @endif

                    @endif


                </div>
                <div class="div15 border-b-r  text-center pt-1 fs-7" style="line-height: 1.2">
                    @if($hasAssyPartNumber && !$hasAssySerialNumber)
                        {{ $item['serial_number'] ?? '' }}
                        @if(!empty($item['serial_number']))
                            <br>&nbsp;
                        @endif
                    @elseif($hasAssySerialNumber && !$hasSerialNumber)
                        {{ $item['assy_serial_number'] }}
                    @else
                        @if($hasAssySerialNumber && $hasSerialNumber)
                            {{ $item['serial_number']}} <br>
                            ({{ $item['assy_serial_number']}})
                        @else
                            {{ $item['serial_number'] }}
                        @endif

                    @endif

{{--                    @if($hasAssySerialNumber && !$hasSerialNumber)--}}
{{--                        {{ $item['assy_serial_number'] }}--}}
{{--                    @else--}}
{{--                        {{ $item['serial_number'] }}--}}
{{--                    @endif--}}
                </div>
                <div class="div16 border-b-r" > </div>
{{--                @if($hasAssyPartNumber && $hasAssySerialNumber && $hasSerialNumber)--}}

{{--                    <div class="div17 border-b-r text-center pt-1 fs-7" style="grid-column: span 5 / span 5;">--}}
{{--                        {{__(' ASSY PN ')}} {{$comp->assy_part_number}}{{__(' ASSY SN ')}} {{$item['assy_serial_number'] ?? ''}}--}}
{{--                    </div>--}}
{{--                    <div class="div22 border-b-r text-center pt-1 fs-75" >--}}
{{--                        @php--}}
{{--                            $reasonCode = $codes->firstWhere('id', $item['reason']);--}}
{{--                        @endphp--}}
{{--                        {{ $reasonCode ? $reasonCode->name : $item['reason'] }}--}}
{{--                    </div>--}}
{{--                @else--}}
                    <div class="div17 border-b-r" > </div>
                    <div class="div18 border-b-r" > </div>
                    <div class="div19 border-b-r" > </div>
                    <div class="div20 border-b-r" > </div>
                    <div class="div21 border-b-r" > </div>
                    <div class="div22 border-b-r text-center pt-1 fs-75" >
                        @php
                            $reasonValue = $item['reason'] ?? '';
                            $reasonCode = $codes->firstWhere('id', $reasonValue);
                        @endphp
                        {{ $reasonCode ? $reasonCode->name : $reasonValue }}
                    </div>
{{--                @endif--}}
                </div>
            @endforeach

            @if($loop->last)
            @for($i=0; $i<20; $i++)
                <div class="log-card-record-row log-card-empty-row" data-empty-index="{{ $i }}" data-default-empty-rows="{{ max(0, $continuationPrintPageRows-count($componentDataPage)) }}" @if($i >= max(0, $continuationPrintPageRows-count($componentDataPage))) hidden @endif>
                <div class="div13 border-l-b-r" style="height: 27px"></div>
                <div class="div14 border-b-r" > </div>
                <div class="div15 border-b-r" > </div>
                <div class="div16 border-b-r" > </div>
                <div class="div17 border-b-r" > </div>
                <div class="div18 border-b-r" > </div>
                <div class="div19 border-b-r" > </div>
                <div class="div20 border-b-r" > </div>
                <div class="div21 border-b-r" > </div>
                <div class="div22 border-b-r" > </div>
                </div>
            @endfor
            @endif

            @if($loop->last)
            <div class="div51 mt-2" style="height: auto; page-break-inside: avoid;">NOTES:</div>
            <div class="div52 fs-7 mt-2" style="grid-column: span 10">
                <div>
                    1. For ultimate lives and/or inspection requirements, refer to Aircraft Airworthiness Data and to the
                    appropriate
                    @foreach($manuals as $manual)
                        @if($manual->id == $current_wo->unit->manual_id)
                            <h7 class=""> {{$manual->reg_sb}}</h7>
                        @endif
                    @endforeach
                    Service Bulletin.
                </div>
                <div>
                    2. It is the Operator's responsibility to ensure these records are fully and accurately maintained.
                </div>
                <div>
                    3. Lives of primary members shall be maintained. Failure to comply may result in premature scrap.
                </div>
                <div>
                    4. Should a primary member be removed from the unit it must be suitably tagged to indicate consumed life.
                </div>
                <div>
                    5. If the Part No. is changed a new Log Card must be completed, transferring relevant information from the previous Card.
                </div> <!-- Содержимое NOTES -->
            </div>
            @endif

        </div>
    </div>
        </div>
        <footer class="log-card-page-footer">
            <div class="text-start">{{__("Form #008")}}</div>
            <div class="text-center">{{$continuationPageIndex + 2}} of {{$totalPrintPages}}</div>
            <div class="text-end pe-4">{{__('Rev#0, 15/Dec/2012   ')}}</div>
        </footer>
    </section>
    @endforeach
</div>
</body>
</html>
