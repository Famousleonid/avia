@extends('mobile.master')

@section('app-container-class', 'mobile-log-card-shell')

@section('style')
    <style>
        .app-container.mobile-log-card-shell {
            height: 100dvh;
            min-height: 0;
            padding-top: env(safe-area-inset-top, 0px);
            padding-left: env(safe-area-inset-left, 0px);
            padding-right: env(safe-area-inset-right, 0px);
        }

        .mobile-log-card-shell > .app-content {
            flex: 1 1 0;
            overflow: hidden;
        }

        .mobile-log-card-shell > .app-footer-spacer { display: none; }

        .mobile-log-card-heading { min-width: 0; }
        .mobile-log-card-title { flex: 0 0 auto; }
        .mobile-log-card-unit { min-width: 0; }

        @media (orientation: landscape) {
            .app-container.mobile-log-card-shell {
                padding-left: calc(16px + env(safe-area-inset-left, 0px));
                padding-right: calc(16px + env(safe-area-inset-right, 0px));
            }

            .mobile-log-card-heading {
                display: flex;
                align-items: baseline;
                gap: .75rem;
            }

            .mobile-log-card-unit { flex: 1 1 auto; }
        }

        .mobile-log-card-page {
            height: 100%;
            min-height: 0;
            display: flex;
            flex-direction: column;
            background: #212529;
            color: #f8f9fa;
        }

        .mobile-log-card-header,
        .mobile-log-card-actions {
            flex: 0 0 auto;
        }

        .mobile-log-card-scroll {
            flex: 1 1 auto;
            min-height: 0;
            overflow-y: auto;
            overscroll-behavior-y: contain;
            -webkit-overflow-scrolling: touch;
            padding-bottom: calc(4rem + env(safe-area-inset-bottom, 0px));
        }

        #mobileLogCardStatus:empty { display: none; }

        .mobile-log-card-row {
            background: #2b3035;
            border: 1px solid #495057;
            border-radius: .65rem;
        }

        .mobile-log-card-row.is-photo-target {
            border-color: #0dcaf0;
            box-shadow: 0 0 0 1px rgba(13, 202, 240, .35);
        }

        .mobile-log-card-field-label {
            color: #8fd7ff;
            font-size: .72rem;
            margin-bottom: .2rem;
        }

        .mobile-log-card-meta {
            font-size: .76rem;
            color: #adb5bd;
        }

        .mobile-log-card-review-modal .modal-dialog {
            width: min(720px, calc(100% - 2rem - env(safe-area-inset-left, 0px) - env(safe-area-inset-right, 0px)));
            height: calc(100dvh - 1rem);
            max-width: none;
            margin: .5rem auto;
            margin-left: max(calc(1rem + env(safe-area-inset-left, 0px)), calc((100% - 720px) / 2));
        }

        .mobile-log-card-review-modal .modal-content {
            height: 100%;
            min-height: 0;
            overflow: hidden;
            border: 1px solid #0dcaf0;
            border-radius: .8rem;
            background: #17232a;
            color: #f8f9fa;
        }

        .mobile-log-card-review-modal .modal-body {
            display: flex;
            min-height: 0;
            flex: 1 1 auto;
            flex-direction: column;
            gap: 1rem;
            overflow-y: auto;
            overscroll-behavior-y: contain;
        }

        .mobile-log-card-review-photo-wrap {
            display: flex;
            height: clamp(190px, 38dvh, 460px);
            min-height: 190px;
            flex: 0 0 auto;
            align-items: center;
            justify-content: center;
            overflow: hidden;
            border: 1px solid #495057;
            border-radius: .65rem;
            background: #050708;
        }

        .mobile-log-card-review-photo {
            width: 100%;
            height: 100%;
            object-fit: contain;
        }

        .mobile-log-card-review-modal .form-control {
            min-height: 52px;
            background-color: #1f2327;
            color: #fff;
            border-color: #6c757d;
            font-size: 1.1rem;
        }

        .mobile-log-card-review-modal .modal-footer {
            flex: 0 0 auto;
            padding-bottom: calc(.75rem + env(safe-area-inset-bottom));
        }

        .mobile-log-card-review-modal .modal-footer .btn {
            min-height: 48px;
            flex: 1 1 0;
        }

        .mobile-log-card-pn-warning {
            margin-top: -.35rem;
            font-size: .78rem;
            line-height: 1.25;
        }

        .mobile-log-card-number-swap {
            width: 38px;
            height: 34px;
            padding: 0;
            border-radius: 50%;
            line-height: 1;
        }

        .mobile-log-card-draft-choice {
            min-width: 0;
            margin: .85rem 0;
            padding: .75rem;
            border-radius: .85rem;
        }
        .mobile-log-card-draft-choice.is-included { border-color: #2bb8cf; }
        .mobile-draft-heading {
            padding: .5rem 0;
            font-size: .85rem;
            font-weight: 600;
        }
        .mobile-draft-top {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: .5rem;
            margin-bottom: .75rem;
        }
        .mobile-draft-top > strong { min-width: 0; overflow-wrap: anywhere; }
        .mobile-draft-options { display: grid; min-width: 0; }
        .mobile-draft-collapse {
            display: grid;
            grid-template-rows: 1fr;
            opacity: 1;
            min-width: 0;
            transition: grid-template-rows 650ms ease-in-out, opacity 650ms ease-in-out, margin-bottom 650ms ease-in-out;
        }
        .mobile-draft-option-slot:not(:last-child) { margin-bottom: .5rem; }
        .mobile-draft-clip { min-height: 0; min-width: 0; overflow: hidden; }
        .mobile-draft-collapse.is-collapsed {
            grid-template-rows: 0fr;
            opacity: 0;
            margin-bottom: 0;
            pointer-events: none;
            /* Let the selected part highlight register before the list folds. */
            transition-delay: 180ms;
        }
        .mobile-draft-collapse[hidden] { display: none; }
        @media (prefers-reduced-motion: reduce) {
            .mobile-draft-collapse { transition: none; }
        }
        .mobile-draft-option {
            display: grid;
            grid-template-columns: minmax(0, 1fr) 24px;
            gap: .6rem;
            align-items: center;
            width: 100%;
            min-height: 64px;
            padding: .75rem;
            margin: 0;
            text-align: left;
            border: 1px solid #65727f;
            border-radius: .6rem;
            background: #252b31;
            color: #f5f7f9;
        }
        .mobile-draft-option[aria-pressed="true"] {
            background: #144b61;
            border: 2px solid #29c9ee;
            padding: calc(.75rem - 1px);
        }
        .mobile-draft-part { min-width: 0; overflow-wrap: anywhere; }
        .mobile-draft-identity { font-size: 1rem; }
        .mobile-draft-identity .mobile-log-card-meta { font-size: .9rem; color: #c3d1dc; }
        .mobile-draft-description { display: block; margin-top: .25rem; color: #cbd3d9; font-size: .9rem; }
        .mobile-draft-mark {
            width: 24px; height: 24px;
            display: grid; place-items: center;
            border: 1px solid #9aaab6; border-radius: 50%;
        }
        .mobile-draft-option[aria-pressed="true"] .mobile-draft-mark {
            background: #29c9ee; color: #102832; border-color: #29c9ee;
        }
        .mobile-draft-details { min-width: 0; display: grid; gap: .65rem; margin-top: 1rem; }
        .mobile-draft-serial-label { color: #bfd2df; font-size: .85rem; }
        .mobile-draft-details .form-control {
            min-height: 52px; font-size: 1rem; margin-top: .35rem; border-radius: .55rem;
        }
        .mobile-draft-photo {
            width: 100%; min-height: 52px; font-size: 1rem;
            background: #243943; color: #60dbf3;
            border: 1px solid #35bedb; border-radius: .55rem;
        }
        .mobile-log-card-draft-choice button:disabled { opacity: .65; }
        .mobile-log-card-draft-choice button:focus-visible { outline: 3px solid #f3d76c; outline-offset: 2px; }
        .mobile-draft-clip button:focus-visible { outline-offset: -5px; }

        .mobile-log-card-draft-choice .form-select,
        .mobile-log-card-draft-choice .form-control,
        .mobile-log-card-row .form-select,
        .mobile-log-card-row .form-control {
            background-color: #1f2327;
            color: #fff;
            border-color: #6c757d;
        }

        .mobile-log-card-draft-choice .form-select:disabled,
        .mobile-log-card-draft-choice .form-control:disabled,
        .mobile-log-card-row .form-select:disabled,
        .mobile-log-card-row .form-control:disabled {
            opacity: .65;
        }
    </style>
@endsection

@section('content')
    <div id="mobileLogCardApp"
         class="mobile-log-card-page"
         data-workorder-id="{{ $workorder->id }}"
         data-workorder-number="{{ $workorder->number }}"
         data-draft-settings-url="{{ route('user-ui-settings.store') }}"
         data-data-url="{{ route('mobile.log-card.data', $workorder->id) }}"
         data-template-url="{{ route('mobile.log-card.template', $workorder->id) }}"
         data-store-url="{{ route('mobile.log-card.store', $workorder->id) }}"
         data-update-url="{{ route('mobile.log-card.update', $workorder->id) }}"
         data-row-url-template="{{ route('mobile.log-card.rows.update', ['logCard' => '__CARD__', 'row' => '__ROW__']) }}"
         data-variant-url-template="{{ route('mobile.log-card.rows.variant.update', ['logCard' => '__CARD__', 'row' => '__ROW__']) }}"
         data-photo-url="{{ route('mobile.log-card.photo.store', $workorder) }}">

        <header class="mobile-log-card-header border-bottom border-info px-3 py-2">
            <div class="mobile-log-card-heading">
                <div class="mobile-log-card-title fw-bold fs-5 text-info">WO {{ $workorder->number }} · Log Card</div>
                <div class="mobile-log-card-unit small text-white-50 text-truncate">
                    {{ $workorder->unit?->part_number ?? '—' }} · {{ $workorder->unit?->name ?? '—' }}
                </div>
            </div>
        </header>

        <div id="mobileLogCardStatus" class="px-3 pt-2"></div>

        <main id="mobileLogCardContent" class="mobile-log-card-scroll px-2">
            <div class="text-center text-white-50 py-5">
                <span class="spinner-border spinner-border-sm me-2"></span>Loading Log Card…
            </div>
        </main>

        <form id="mobileLogCardPhotoForm" class="d-none" enctype="multipart/form-data">
            <input id="mobileLogCardPhotoInput" type="file" name="photo" accept="image/*" capture="environment" data-mobile-photo-retry>
        </form>

        <div id="mobileLogCardRecognition" class="modal fade mobile-log-card-review-modal" tabindex="-1"
             aria-labelledby="mobileLogCardRecognitionTitle" aria-hidden="true"
             data-bs-backdrop="static" data-bs-keyboard="false">
            <div class="modal-dialog">
                <div class="modal-content">
                    <div class="modal-header border-secondary">
                        <div>
                            <h2 id="mobileLogCardRecognitionTitle" class="modal-title fs-5 text-info mb-1">
                                <i class="bi bi-stars me-1"></i>Check photographed numbers
                            </h2>
                            <div id="mobileLogCardRecognitionMeta" class="small text-white-50" aria-live="polite"></div>
                        </div>
                    </div>
                    <div class="modal-body p-3">
                        <div class="mobile-log-card-review-photo-wrap">
                            <img id="mobileLogCardRecognitionPhoto" class="mobile-log-card-review-photo"
                                 alt="Photographed component nameplate">
                        </div>
                        <div id="mobileLogCardPartNumberWarning" class="mobile-log-card-pn-warning text-warning d-none"
                             role="status"></div>
                        <div class="d-grid gap-2">
                            <div>
                                <label class="mobile-log-card-field-label fs-6" for="recognizedPartNumber">Part number</label>
                                <input id="recognizedPartNumber" type="text" class="form-control" maxlength="255"
                                       autocomplete="off" autocapitalize="characters" spellcheck="false">
                            </div>
                            <button type="button" class="btn btn-sm btn-outline-info mobile-log-card-number-swap mx-auto"
                                    data-swap-recognized-numbers title="Swap P/N and S/N" aria-label="Swap part number and serial number">
                                <i class="bi bi-arrow-down-up"></i>
                            </button>
                            <div>
                                <label class="mobile-log-card-field-label fs-6" for="recognizedSerialNumber">Serial number</label>
                                <input id="recognizedSerialNumber" type="text" class="form-control" maxlength="255"
                                       autocomplete="off" autocapitalize="characters" spellcheck="false">
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer flex-nowrap border-secondary">
                        <button type="button" class="btn btn-outline-light" data-retake-recognition>
                            <i class="bi bi-camera me-1"></i>Retake
                        </button>
                        <button type="button" class="btn btn-info" data-apply-recognition disabled>
                            <i class="bi bi-check2-circle me-1"></i>Confirm
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </div>
@endsection

@section('scripts')
    <script src="{{ asset('js/mobile-log-card.js') }}?v={{ filemtime(public_path('js/mobile-log-card.js')) }}"></script>
@endsection
