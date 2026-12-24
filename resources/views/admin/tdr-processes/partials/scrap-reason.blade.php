@php $reasonFieldId = 'scrap-reason-' . \Illuminate\Support\Str::uuid(); @endphp
<div data-scrap-reasons="{{ route('scrap-reasons.index') }}">
    <label for="{{ $reasonFieldId }}">{{ __('Reason') }}</label>
    <div class="input-group input-group-sm">
        <textarea id="{{ $reasonFieldId }}" class="form-control" name="scrap_reason" rows="2" required
                  maxlength="1000" placeholder="{{ __('Type a reason or choose from the list') }}">{{ $reasonValue ?? '' }}</textarea>
        <button type="button" class="btn btn-outline-secondary dropdown-toggle px-3" data-reason-toggle
                aria-expanded="false" aria-controls="{{ $reasonFieldId }}-choices"
                aria-label="{{ __('Choose a scrap reason') }}"></button>
    </div>
    <div id="{{ $reasonFieldId }}-choices" class="border rounded bg-body mt-1 shadow-sm" data-reason-menu hidden>
        <div class="list-group list-group-flush small overflow-auto" data-reason-list style="max-height:min(15rem,32vh)"></div>
        @if(auth()->user()->canManageScrapReasons())
            <button type="button" class="btn btn-sm btn-link text-decoration-none w-100 text-start border-top rounded-0"
                    data-reason-edit disabled>{{ __('Edit scrap reasons…') }}</button>
            <template data-reason-editor>
                <dialog aria-label="{{ __('Edit scrap reasons') }}" class="bg-body text-body border rounded-3 shadow p-3"
                        style="width:min(510px,95vw)">
                    <h5>{{ __('Edit scrap reasons') }}</h5>
                    <p class="small text-body-secondary mb-2">{{ __('Shared by Part Processes and Form 120. Previous scrap records stay unchanged.') }}</p>
                    <fieldset>
                        <div class="overflow-auto pe-1" style="max-height:48vh" data-reason-rows></div>
                        <template data-reason-row>
                            <div class="d-flex gap-1 mb-1">
                                <input class="form-control form-control-sm" required maxlength="250" aria-label="{{ __('Reason') }}">
                                <button type="button" class="btn btn-sm btn-outline-secondary" data-move="-1" aria-label="{{ __('Move up') }}">↑</button>
                                <button type="button" class="btn btn-sm btn-outline-secondary" data-move="1" aria-label="{{ __('Move down') }}">↓</button>
                                <button type="button" class="btn btn-sm btn-outline-danger" data-remove aria-label="{{ __('Remove reason') }}">×</button>
                            </div>
                        </template>
                        <button type="button" class="btn btn-sm btn-link ps-0 text-decoration-none" data-add>{{ __('+ Add reason') }}</button>
                        <div role="alert" class="small text-danger"></div>
                        <div class="d-flex gap-2 mt-2">
                            <button type="button" class="btn btn-sm btn-outline-primary" data-reload hidden>{{ __('Reload list') }}</button>
                            <button type="button" class="btn btn-sm btn-outline-secondary ms-auto" data-close>{{ __('Cancel') }}</button>
                            <button type="button" class="btn btn-sm btn-primary" data-save>{{ __('Save') }}</button>
                        </div>
                    </fieldset>
                </dialog>
            </template>
        @endif
    </div>
</div>
