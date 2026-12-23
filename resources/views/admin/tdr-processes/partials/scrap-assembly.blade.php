<div data-scrap-assembly hidden class="mb-2">
    <label class="w-100">Replacement ASSY
        <select name="assembly_id" class="form-select form-select-sm mt-1" required disabled>
            @if(count($assemblies ?? []) > 1)
                <option value="">Select assembly</option>
            @endif
            @foreach($assemblies ?? [] as $assembly)
                <option value="{{ $assembly['id'] }}" data-existing="{{ (int) $assembly['existing'] }}"
                        data-order="{{ $assembly['reuse']['id'] ?? 0 }}" data-archived="{{ (int) ($assembly['reuse']['archived'] ?? false) }}"
                        data-partial="{{ (int) $assembly['partial'] }}">{{ $assembly['label'] }}</option>
            @endforeach
        </select>
    </label>
    <input type="hidden" name="expected_order_id" disabled>
    <div class="small mt-1" role="status" data-existing-assy hidden></div>
    <label class="small mt-2" data-archive-confirm hidden>
        <input type="checkbox" name="confirm_archived_order" required disabled>
        I verified this order is still valid. Restore it in Parts List without increasing the quantity.
    </label>
</div>
