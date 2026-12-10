@extends('admin.master')

@section('style')
    <link rel="stylesheet" href="{{ asset('css/tdrs/work-estimate.css') }}?v={{ filemtime(public_path('css/tdrs/work-estimate.css')) }}">
@endsection

@section('content')
    <div class="card m-2 work-estimate-card">
        @include('admin.workorders.partials.status-tabs')
        <form id="workEstimate" class="work-estimate-form" novalidate data-no-spinner
              data-save-url="{{ route('tdrs.work-estimate.update', $workorder) }}"
              data-preview-url="{{ route('tdrs.work-estimate.preview', $workorder) }}"
              data-pdf-url="{{ route('tdrs.work-estimate.pdf', $workorder) }}"
              data-print-url="{{ route('tdrs.work-estimate.print', $workorder) }}"
              data-revision="{{ $draft['revision'] }}" data-max-lines="{{ \App\Services\WorkEstimate::MAX_LINES }}">
            <div class="card-header d-flex flex-wrap align-items-center gap-2 work-estimate-toolbar">
                <a class="btn btn-sm btn-outline-info" href="{{ route('workorders.status.estimates', ['number' => $workorder->number]) }}">
                    <i class="bi bi-arrow-left" aria-hidden="true"></i> {{ __('WO Status') }}
                </a>
                <h1 class="h5 mb-0 me-auto">{{ __('Work Estimate') }} <span class="text-body-secondary">· WO {{ $workorder->number }}</span></h1>
                <button type="submit" class="btn btn-sm btn-primary" value="save">{{ __('Save Draft') }}</button>
                <button type="submit" class="btn btn-sm btn-outline-info" value="preview"
                        title="{{ __('Preview document') }}" aria-label="{{ __('Preview document') }}">
                    <i class="bi bi-eye" aria-hidden="true"></i>
                </button>
                <button type="submit" class="btn btn-sm btn-outline-primary" value="pdf" aria-label="{{ __('Download PDF') }}">
                    <i class="bi bi-file-earmark-pdf" aria-hidden="true"></i>
                    <span class="d-none d-sm-inline">{{ __('Download PDF') }}</span><span class="d-sm-none">PDF</span>
                </button>
                <button type="submit" class="btn btn-sm btn-outline-info" value="print">
                    <i class="bi bi-printer" aria-hidden="true"></i> {{ __('Print') }}
                </button>
            </div>

            <div class="card-body work-estimate-body">
                <div class="alert alert-danger py-2" data-fallback-notice role="alert" hidden></div>
                <fieldset class="work-estimate-fields" data-estimate-fields>
                    <div class="row g-3">
                        @foreach(['to' => __('To'), 'ship_to' => __('Ship To')] as $key => $label)
                            <div class="col-12 col-md-6">
                                <label class="form-label" for="estimate-{{ $key }}">{{ $label }}</label>
                                <textarea class="form-control form-control-sm" id="estimate-{{ $key }}" data-header="{{ $key }}"
                                          maxlength="1000" rows="3">{{ $draft['header'][$key] }}</textarea>
                            </div>
                        @endforeach
                        @foreach([
                            'reference' => [__('Ref #'), 140], 'phone' => [__('Phone'), 100], 'email' => [__('Email'), 200],
                            'part_number' => [__('Unit P/N'), 140], 'description' => [__('Unit Description'), 250],
                            'serial_number' => [__('Unit S/N'), 100],
                        ] as $key => [$label, $limit])
                            <div class="col-12 col-sm-6 col-xl-4">
                                <label class="form-label" for="estimate-{{ $key }}">{{ $label }}</label>
                                <input class="form-control form-control-sm" id="estimate-{{ $key }}" data-header="{{ $key }}"
                                       maxlength="{{ $limit }}" value="{{ $draft['header'][$key] }}">
                            </div>
                        @endforeach
                        <div class="col-6 col-md-4">
                            <label class="form-label" for="estimate-quantity">{{ __('Unit Qty') }}</label>
                            <input class="form-control form-control-sm" id="estimate-quantity" data-header="quantity" type="number"
                                   min="0" max="999999" required value="{{ $draft['header']['quantity'] }}">
                        </div>
                        <div class="col-6 col-md-4">
                            <label class="form-label" for="estimate-date">{{ __('Estimate Date') }}</label>
                            <input class="form-control form-control-sm" id="estimate-date" data-header="date" type="date"
                                   value="{{ $draft['header']['date'] }}">
                        </div>
                        <div class="col-6 col-md-4">
                            <label class="form-label" for="estimate-currency">{{ __('Currency') }}</label>
                            <input class="form-control form-control-sm text-uppercase" id="estimate-currency" data-header="currency"
                                   list="estimate-currencies" maxlength="3" pattern="[A-Za-z]{3}" value="{{ $draft['header']['currency'] }}">
                            <datalist id="estimate-currencies">
                                <option value="CAD"><option value="USD"><option value="AUD"><option value="EUR"><option value="GBP">
                            </datalist>
                        </div>
                    </div>

                    <details class="mt-3">
                        <summary>{{ __('Additional document fields') }}</summary>
                        <div class="row g-3 mt-1">
                            @foreach(\App\Services\WorkEstimate::PAPER_HEADER_FIELDS as $key => $label)
                                <div class="col-6 col-md-4 col-xl-3">
                                    <label class="form-label" for="estimate-{{ $key }}">{{ __($label) }}</label>
                                    <input class="form-control form-control-sm" id="estimate-{{ $key }}" data-header="{{ $key }}"
                                           maxlength="100" value="{{ $draft['header'][$key] }}">
                                </div>
                            @endforeach
                        </div>
                    </details>

                    <div class="row g-3 mt-1">
                        @foreach([
                            'symptoms' => __('Symptoms'), 'faults' => __('Faults'),
                            'tariff_surcharge' => __('Implementation of Tariff Surcharge'),
                            'corrective_actions' => __('Corrective Actions'), 'terms' => __('Terms'),
                        ] as $key => $label)
                            <div class="col-12 col-lg-6">
                                <label class="form-label" for="estimate-{{ $key }}">{{ $label }}</label>
                                <textarea class="form-control form-control-sm" id="estimate-{{ $key }}" data-section="{{ $key }}"
                                          rows="4" maxlength="12000">{{ $draft['sections'][$key] }}</textarea>
                            </div>
                        @endforeach
                    </div>

                    <div class="d-flex flex-wrap align-items-center gap-2 mt-4 mb-2">
                        <h2 class="h6 mb-0 me-auto">{{ __('Estimate Lines') }}</h2>
                        <input class="form-control form-control-sm w-auto" type="search" data-row-search
                               aria-label="{{ __('Find P/N or description') }}" placeholder="{{ __('Find P/N or description') }}">
                        <label class="form-check-label d-flex align-items-center gap-1">
                            <input class="form-check-input mt-0" type="checkbox" data-unpriced-only> {{ __('Unpriced only') }}
                        </label>
                        <button class="btn btn-sm btn-outline-primary" type="button" data-add-line>
                            <i class="bi bi-plus-lg" aria-hidden="true"></i> {{ __('Add Line') }}
                        </button>
                    </div>

                    <div class="work-estimate-table" tabindex="0" aria-label="{{ __('Estimate Lines') }}">
                        <table class="table table-sm align-middle mb-0">
                            <colgroup>
                                <col class="estimate-part"><col><col class="estimate-quantity"><col class="estimate-condition">
                                <col class="estimate-category"><col class="estimate-money"><col class="estimate-money"><col class="estimate-remove">
                            </colgroup>
                            <thead class="table-light">
                                <tr>
                                    <th scope="col">{{ __('P/N or Service') }}</th><th scope="col">{{ __('Description') }}</th>
                                    <th scope="col">{{ __('Qty') }}</th><th scope="col">{{ __('Condition') }}</th>
                                    <th scope="col">{{ __('Category') }}</th><th scope="col">{{ __('Unit Price') }}</th>
                                    <th scope="col" class="text-end">{{ __('Amount') }}</th><th scope="col"><span class="visually-hidden">{{ __('Remove') }}</span></th>
                                </tr>
                            </thead>
                            <tbody data-estimate-lines>
                                @foreach($draft['lines'] as $line)
                                    @include('admin.work-estimates.line', ['line' => $line])
                                @endforeach
                            </tbody>
                        </table>
                        <p data-no-lines class="text-body-secondary m-2" hidden>{{ __('No matching lines.') }}</p>
                    </div>
                    <div class="d-flex flex-wrap justify-content-end align-items-baseline column-gap-3 row-gap-1 mt-2" aria-live="polite">
                        <span class="text-body-secondary" data-unpriced-count></span>
                        <span>{{ __('Priced lines subtotal') }}</span>
                        <strong data-estimate-subtotal>0.00</strong>
                    </div>
                </fieldset>
                <template data-empty-line>
                    @include('admin.work-estimates.line', ['line' => ['quantity' => 1]])
                </template>
            </div>
        </form>
    </div>
@endsection

@section('scripts')
    <script src="{{ asset('js/tdrs/work-estimate.js') }}?v={{ filemtime(public_path('js/tdrs/work-estimate.js')) }}" defer></script>
@endsection
