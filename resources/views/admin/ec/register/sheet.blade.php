<div class="ec-sheet-paper">
    <table class="ec-sheet">
        <colgroup>
            <col class="ec-sheet-sec-column">
            @foreach([55, 144] as $pixels)
                <col style="width:{{ $pixels }}px">
            @endforeach
            <col class="ec-sheet-description-column">
            <col class="ec-sheet-assembly-column">
            <col class="ec-sheet-part-column">
            <col class="ec-sheet-applicability-column">
            <col class="ec-sheet-applicability-variant-column">
            <col style="width:89px">
            <col class="ec-sheet-approval-column">
            <col style="width:89px">
            <col class="ec-sheet-wo-column">
            <col class="ec-sheet-attachments-column">
            <col class="ec-sheet-notes-column">
        </colgroup>
        <thead>
            <tr class="ec-sheet-logo">
                <td colspan="14"><img src="{{ asset('img/ec-form120-logo.png') }}" width="167" height="41" alt="Aviatechnik Corporation"></td>
            </tr>
            <tr class="ec-sheet-title">
                <td colspan="2"></td>
                <td colspan="6"><span>           INDEX OF STANDARDS EQUIVALENT TO OEM USED BY</span><span>         AVIATECHNIK CORPORATION</span></td>
                <td colspan="6"></td>
            </tr>
            <tr class="ec-sheet-divider">
                <td colspan="14">
                    <div class="ec-workbook-state" role="group" aria-label="EC correspondence filters">
                        @foreach(\App\Models\EcRegisterEntry::CORRESPONDENCE_FILTERS as $state => $label)
                            <label>
                                <input type="checkbox" class="form-check-input" data-ec-correspondence-filter="{{ $state }}"
                                       @checked(!empty($filters[$state]))>
                                <span>{{ $label }}</span>
                            </label>
                        @endforeach
                    </div>
                </td>
            </tr>
            <tr class="ec-sheet-gap"><td colspan="14"></td></tr>
            <tr class="ec-sheet-headings">
                <th scope="col" data-ec-sort-heading="sec">Sec</th>
                <th scope="col">Type</th>
                <th scope="col" id="ec-customer-heading">Customer</th>
                <th scope="col" class="ec-sheet-description-heading" data-ec-sort-heading="description">Repair / Modification Part Description</th>
                <th scope="col">End Assy/<br>Part No.</th>
                <th scope="col">Affected<br>Part No.</th>
                <th scope="colgroup" colspan="2">Applicability</th>
                <th scope="col">Sent Date</th>
                <th scope="col" class="ec-sheet-approval-heading">Approval No.</th>
                <th scope="col">Issue Date</th>
                <th scope="col" data-ec-sort-heading="wo">WO No.</th>
                <th scope="col" class="ec-sheet-attachments">PDF</th>
                <th scope="col">NOTES</th>
            </tr>
            <tr class="ec-sheet-section ec-sheet-concessions">
                <td>1</td><th scope="rowgroup" colspan="10">OEM APPROVED CONCESSIONS (RO/RD)</th><td></td><td></td><td></td>
            </tr>
            <tr class="ec-sheet-section ec-sheet-filter-row">
                @foreach(\App\Models\EcRegisterEntry::REGISTER_COLUMNS as $column => $field)
                    <td>
                        @unless($column === 'B')
                            @include('admin.ec.register.column-filter', [
                                'column' => $column, 'label' => \App\Models\EcRegisterEntry::REGISTER_LABELS[$field],
                            ])
                        @endunless
                    </td>
                    @if($field === 'workorder_number')
                        <td></td>
                    @endif
                @endforeach
            </tr>
        </thead>
        <tbody data-ec-records="CONC"></tbody>
        <tbody data-ec-drafts aria-label="New EC rows">
            @for($row = 0; $row < \App\Services\EcForm120::CONCESSION_ENTRY_ROWS; $row++)
                @include('admin.ec.register.sheet-row', ['entry' => null, 'format' => []])
            @endfor
        </tbody>
        <tbody>
            <tr class="ec-sheet-section ec-sheet-rda">
                <td>2</td><th scope="rowgroup" colspan="13">RDA</th>
            </tr>
        </tbody>
        <tbody data-ec-records="RDA"></tbody>
        <tbody class="ec-sheet-footer">
            <tr class="ec-sheet-footer-note">
                <td colspan="3"></td><td colspan="11">                   This document meets the requirements established in the Aviatechnik Corporation Maintenance Policy Manual</td>
            </tr>
            <tr class="ec-sheet-signature">
                <td colspan="3"></td><td>Quality Manager</td><td colspan="2" class="ec-sheet-signature-line"></td>
                <td>Date:</td><td class="ec-sheet-signature-line">01/Sep/2026</td><td colspan="6"></td>
            </tr>
            <tr class="ec-sheet-stamp">
                <td colspan="4"></td><td>Signature/Stamp</td><td colspan="9"></td>
            </tr>
        </tbody>
    </table>
    <div class="ec-sheet-page-footer">
        <span>Form # 120</span><span>Rev # 0, 15/Dec/2012</span>
    </div>
</div>
<p class="ec-sheet-empty" data-ec-empty role="status" @if($total > 0) hidden @endif>No EC records match these filters.</p>
