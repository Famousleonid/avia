<th>
    <div class="marketing-workorder-date-filter">
        <button type="button" class="btn btn-sm marketing-workorder-date-operator"
                data-workorder-date-operator="lt" aria-label="{{ $label }} comparison: before" title="Before selected date">&lt;</button>
        <input type="text" data-workorder-filter="{{ $field }}" placeholder="Date" maxlength="11" data-project-date data-project-date-capital autocomplete="off" aria-label="{{ $label }} filter">
    </div>
</th>
