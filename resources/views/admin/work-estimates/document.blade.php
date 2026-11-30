@php
    $header = $draft['header'];
    $sections = $draft['sections'];
    $printing = $printing ?? false;
@endphp
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Work Estimate · WO {{ $workorder->number }}</title>
    <style>
        @page { size: letter; margin: 102pt 34pt 120pt; }
        * { box-sizing: border-box; }
        body { margin: 0; color: #111; font: 8.5pt/1.17 'DejaVu Sans', Arial, sans-serif; }
        .estimate-letterhead { position: fixed; top: -87pt; left: 0; right: 0; }
        .letterhead-table, .address-table, .unit-table, .usage-table, .identity-table, .line-table {
            width: 100%; table-layout: fixed; border-collapse: collapse;
        }
        .letterhead-table { border: .7pt solid #111; }
        .letterhead-table td { height: 78pt; padding: 4pt 6pt; vertical-align: top; }
        .letterhead-table td + td { width: 31.5%; }
        .company-name { display: block; font: bold 19pt/1.1 'Times New Roman', 'Times', serif; margin-bottom: 2pt; }
        .address-table, .unit-table, .usage-table, .identity-table { border: .7pt solid #111; }
        .address-table td { width: 50%; height: 86pt; padding: 5pt 6pt; vertical-align: top; border: .7pt solid #111; overflow-wrap: break-word; }
        .address-label { font-size: 12pt; font-weight: bold; display: block; }
        .address-value { font: bold 10.5pt/1.18 'Times New Roman', 'Times', serif; }
        .unit-table td, .usage-table td, .identity-table td { vertical-align: top; padding: 3pt 5pt; overflow-wrap: break-word; }
        .unit-table td:first-child, .identity-table td:first-child { padding-left: 27pt; }
        .unit-table td:nth-child(1) { width: 25.5%; }
        .unit-table td:nth-child(2) { width: 20.9%; }
        .unit-table td:nth-child(3) { width: 22.8%; }
        .unit-table td:nth-child(4) { width: 17.6%; }
        .unit-table td:nth-child(5) { width: 13.2%; }
        .unit-table td[colspan="2"] { width: 30.8%; }
        .usage-table td { text-align: center; width: 16.66%; }
        .identity-table td:first-child { width: 70%; }
        .document-text { border-left: .7pt solid #111; border-right: .7pt solid #111; padding: 4pt 5pt 2pt; }
        .document-section { margin: 0 0 6pt; overflow-wrap: break-word; }
        .document-section h2, .document-section h3 { margin: 0 0 3pt; font-size: 8.5pt; }
        .document-section h3 { font-weight: normal; }
        .document-section p { margin: 0 0 2pt 49pt; }
        .document-section .terms { margin-top: 7pt; }
        .line-table { border: .7pt solid #111; }
        .line-table td { padding: 2pt 4pt; text-align: left; vertical-align: top; overflow-wrap: break-word; }
        .line-table td:nth-child(1) { width: 25.5%; padding-left: 16pt; }
        .line-table td:nth-child(2) { width: 35.5%; }
        .line-table td:nth-child(3) { width: 5%; }
        .line-table td:nth-child(4) { width: 9%; }
        .line-table td:nth-child(5) { width: 25%; }
        .line-table .table-caption-space td { padding: 0; height: 12pt; }
        .line-table tr { page-break-inside: avoid; }
        .line-table .numeric { text-align: right; }
        .print-toolbar { display: none; }

        @media screen {
            body.work-estimate-preview { background: #e9edf0; }
            .work-estimate-preview .estimate-letterhead { position: static; max-width: 8.5in; margin: 12pt auto 0; padding: 20pt 30pt 0; background: white; }
            .work-estimate-preview .estimate-sheet { max-width: 8.5in; margin: 0 auto 24pt; padding: 0 30pt 24pt; background: white; }
            .work-estimate-preview .print-toolbar { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; padding: 8px 12px; background: #202833; }
            .print-toolbar button, .print-toolbar a { padding: 5px 10px; color: #202833; background: #fff; border: 1px solid #929aa4; border-radius: 4px; font: inherit; text-decoration: none; cursor: pointer; }
            .work-estimate-preview .lines-wrapper { overflow-x: auto; }
            .work-estimate-preview .line-table { min-width: 34rem; }
        }
        @media screen and (max-width: 600px) {
            .work-estimate-preview .estimate-letterhead { padding: 12pt 12pt 0; }
            .work-estimate-preview .estimate-sheet { padding: 0 12pt 12pt; }
            .company-name { font-size: 14pt; }
            .work-estimate-preview .document-section p { margin-left: 16pt; }
        }

        @if($printing)
        @media print {
            .estimate-print-margins .estimate-letterhead { display: none; }
            @page {
                @top-left {
                    content: "Aviatechnik Corporation\A 710 Gana Crt\A Mississauga, ON L5S 1P2\A Canada\A Ph: 905-890-7778,";
                    white-space: pre;
                    font: 8.5pt/1.17 Arial, sans-serif;
                    box-sizing: border-box;
                    width: 100%;
                    margin-top: 15pt;
                    padding: 4pt 6pt;
                    border: .7pt solid #111;
                    text-align: left;
                    vertical-align: top;
                }
            }
        }
        @endif
    </style>
</head>
<body @if($printing) class="work-estimate-preview" @endif>
@if($printing)
    <nav class="print-toolbar" aria-label="Work Estimate actions">
        <a href="{{ route('tdrs.work-estimate.edit', $workorder) }}">Back to Estimate</a>
        <button type="button" onclick="window.print()">Print</button>
        <a href="{{ route('tdrs.work-estimate.pdf', $workorder) }}">Download PDF</a>
    </nav>
@endif
    <div class="estimate-letterhead">
        <table class="letterhead-table" role="presentation">
            <tr>
                <td>
                    <span class="company-name">Aviatechnik Corporation</span>
                    710 Gana Crt<br>Mississauga, ON L5S 1P2<br>Canada<br>Ph: 905-890-7778,
                </td>
                <td></td>
            </tr>
        </table>
    </div>

<main class="estimate-sheet">
    <table class="address-table" role="presentation">
        <tr>
            <td><span class="address-label">To:</span><div class="address-value">{!! nl2br(e($header['to'])) !!}</div></td>
            <td><span class="address-label">Ship To:</span><div class="address-value">{!! nl2br(e($header['ship_to'])) !!}</div></td>
        </tr>
    </table>
    <table class="unit-table" role="presentation">
        <colgroup><col style="width:25.5%"><col style="width:20.9%"><col style="width:22.8%"><col style="width:17.6%"><col style="width:13.2%"></colgroup>
        <tr>
            <td>Ref #: {{ $header['reference'] }}</td>
            <td>Phone #: {{ $header['phone'] }}</td>
            <td>Fax #: {{ $header['fax'] }}</td>
            <td colspan="2">Email: {{ $header['email'] }}</td>
        </tr>
        <tr>
            <td>Code: {{ $header['code'] }}</td>
            <td>Site: {{ $header['site'] }}</td>
            <td>PN: {{ $header['part_number'] }}</td>
            <td colspan="2">Descr: {{ $header['description'] }}</td>
        </tr>
        <tr>
            <td>Qty: {{ $header['quantity'] }}</td>
            <td>Station: {{ $header['station'] }}</td>
            <td>Make: {{ $header['make'] }}</td>
            <td>Model: {{ $header['model'] }}</td>
            <td>Mfg: {{ $header['mfg'] }}</td>
        </tr>
    </table>
    <table class="usage-table" role="presentation">
        <tr>
            @foreach(['tsn', 'tso', 'tsr', 'csn', 'cso', 'csr'] as $key)
                <td>{{ strtoupper($key) }}: {{ $header[$key] }}</td>
            @endforeach
        </tr>
    </table>
    <table class="identity-table" role="presentation">
        <tr><td></td><td>Engine Number: {{ $header['engine_number'] }}</td></tr>
        <tr><td></td><td>Tail Number: {{ $header['tail_number'] }}</td></tr>
    </table>

    <div class="document-text">
        <div class="document-section">Serial Numbers: {{ $header['serial_number'] }}</div>
        @foreach(['symptoms' => ['Symptoms:', 'Symptom'], 'faults' => ['Faults:', 'Fault Found']] as $key => [$title, $caption])
            <section class="document-section">
                <h2>{{ $title }}</h2>
                <h3>{{ $caption }}</h3>
                @if(filled($sections[$key]))
                    <p>{!! nl2br(e($sections[$key])) !!}</p>
                @endif
            </section>
        @endforeach
        <section class="document-section">
            <h2>Corrective Actions:</h2>
            @if(filled($sections['tariff_surcharge']))
                <h3>Implementation of Tariff Surcharge</h3>
                <p>{!! nl2br(e($sections['tariff_surcharge'])) !!}</p>
            @endif
            <h3>Corrective Action</h3>
            @if(filled($sections['corrective_actions']))
                <p>{!! nl2br(e($sections['corrective_actions'])) !!}</p>
            @endif
            @if(filled($sections['terms']))
                <p class="terms">{!! nl2br(e($sections['terms'])) !!}</p>
            @endif
        </section>
    </div>

    @if($draft['lines'])
        <div class="lines-wrapper">
            <table class="line-table">
                <colgroup>
                    <col style="width:25.5%"><col style="width:35.5%"><col style="width:5%"><col style="width:9%"><col style="width:25%">
                </colgroup>
                <tbody>
                    <tr class="table-caption-space" aria-hidden="true"><td></td><td></td><td></td><td></td><td></td></tr>
                    @foreach($draft['lines'] as $line)
                        <tr>
                            <td>{{ $line['part_number'] }}</td><td>{{ $line['description'] }}</td><td class="numeric">{{ $line['quantity'] }}</td>
                            <td>{{ $line['condition'] }}</td><td>{{ $line['category'] }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</main>
@if($printing)
    <script>
        const printStyles = document.createElement('style');
        printStyles.textContent = '@page { @top-left { content: "" } }';
        document.head.append(printStyles);
        if (printStyles.sheet?.cssRules[0]?.cssRules?.length) {
            document.documentElement.classList.add('estimate-print-margins');
        }
        printStyles.remove();
        window.addEventListener('load', () => window.print(), { once: true });
    </script>
@endif
</body>
</html>
